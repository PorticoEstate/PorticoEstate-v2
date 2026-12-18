<?php

namespace App\modules\booking\controllers;

use App\modules\phpgwapi\services\Log;
use App\modules\phpgwapi\services\Settings;
use App\modules\booking\models\Application;
use App\modules\booking\models\ApplicationComment;
use App\modules\booking\models\Date;
use App\modules\booking\models\Document;
use App\modules\booking\models\Order;
use App\modules\booking\repositories\ApplicationRepository;
use App\modules\booking\repositories\HospitalityOrderRepository;
use App\modules\booking\services\CateringChangeText;
use App\modules\booking\services\TranslationLangSwitch;
use App\modules\booking\services\ApplicationChangeRequestService;
use App\modules\booking\services\ApplicationService;
use App\modules\booking\services\DocumentService;
use App\helpers\ResponseHelper;

use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;
use Exception;
use Sanitizer;

/**
 * REST API controller for booking applications (admin).
 *
 * Core application data is returned by show().
 * Sub-resources each have their own endpoint.
 */
class ApplicationController
{
	protected int $currentAccountId;
	protected ApplicationRepository $repo;
	protected ApplicationService $service;

	public function __construct(ContainerInterface $container)
	{
		$userSettings = Settings::getInstance()->get('user');
		$this->currentAccountId = (int) ($userSettings['account_id'] ?? 0);
		$this->repo = new ApplicationRepository();
		$this->service = new ApplicationService($this->repo);
	}

	private function getApplicationId(array $args): int
	{
		return (int) ($args['id'] ?? 0);
	}

	private function httpCode(\Throwable $e): int
	{
		$code = (int) $e->getCode();
		return ($code >= 400 && $code < 600) ? $code : 500;
	}

	// ── GET /booking/applications/{id} ─────────────────────────────────

	/**
	 * @OA\Get(
	 *     path="/booking/applications/{id}",
	 *     summary="Get full application data with toolbar metadata",
	 *     tags={"Applications"},
	 *     @OA\Parameter(name="id", in="path", required=true, description="Application ID", @OA\Schema(type="integer")),
	 *     @OA\Response(
	 *         response=200,
	 *         description="Application data including computed fields, organization, recurring data, and toolbar metadata",
	 *         @OA\JsonContent(type="object")
	 *     ),
	 *     @OA\Response(response=400, description="Missing application ID"),
	 *     @OA\Response(response=404, description="Application not found"),
	 *     @OA\Response(response=500, description="Server error")
	 * )
	 */
	public function show(Request $request, Response $response, array $args): Response
	{
		$id = $this->getApplicationId($args);
		if (!$id) {
			return ResponseHelper::sendErrorResponse(['error' => 'Missing application ID'], 400);
		}

		try {
			$row = $this->repo->getById($id);
			if (!$row) {
				return ResponseHelper::sendErrorResponse(['error' => 'Application not found'], 404);
			}

			// Hydrate model with table columns
			$app = new Application($row);

			// Computed fields
			if (!empty($row['activity_id'])) {
				$app->activity_name = $this->repo->fetchActivityName((int) $row['activity_id']);
			}
			if (!empty($row['case_officer_id'])) {
				$app->case_officer_name = $this->repo->fetchAccountName((int) $row['case_officer_id']);
				$app->case_officer_is_current_user = ((int) $row['case_officer_id'] === $this->currentAccountId);
			}

			$relatedInfo = $this->repo->getRelatedApplications($id);
			$app->parent_id = $relatedInfo['parent_id'];
			$app->related_application_count = $relatedInfo['total_count'];

			// Count associations across all related apps (matches the table)
			$totalAssociations = 0;
			foreach ($relatedInfo['application_ids'] as $appId) {
				$totalAssociations += $this->repo->countAssociations($appId);
			}
			$app->num_associations = $totalAssociations;

			// Associations of THIS application alone, for the accept gate. Accept
			// is decided per row: ApplicationService::acceptApplication refuses a
			// row with none of its own, whatever its combined siblings hold, so
			// the gate uses the same call rather than the group sum above.
			$ownAssociations = $this->repo->countAssociations($id);

			// Is simple booking?
			$resources = $this->repo->fetchResources($id);
			$simple = true;
			foreach ($resources as $r) {
				if (empty($r['simple_booking'])) {
					$simple = false;
					break;
				}
			}

			// Organization
			$organization = null;
			if (!empty($row['customer_organization_number'])) {
				$organization = $this->repo->fetchOrganizationByNumber($row['customer_organization_number']);
			}

			// Recurring data
			$recurringData = null;
			$seasonInfo = null;
			$rawRecurring = $row['recurring_info'] ?? null;
			if (!empty($rawRecurring) && is_string($rawRecurring)) {
				$recurringData = json_decode($rawRecurring, true);
			} elseif (is_array($rawRecurring)) {
				$recurringData = $rawRecurring;
			}
			if (is_array($recurringData) && !empty($row['building_id'])) {
				$dates = $this->repo->fetchDates($id);
				if (!empty($dates)) {
					$season = $this->repo->fetchSeasonInfo((int) $row['building_id'], $dates[0]['from_']);
					if ($season) {
						$seasonInfo = [
							'name'           => $season['name'],
							'from_'          => $season['from_'],
							'to_'            => $season['to_'],
							'is_outseason'   => !empty($recurringData['outseason']),
							'has_custom_end' => !empty($recurringData['repeat_until']),
						];
					}
				}
			}

			$result = $app->serialize();
			$result['simple'] = $simple;
			$result['organization'] = $organization;
			$result['recurring_data'] = $recurringData;
			$result['season_info'] = $seasonInfo;

			// building_name on the row is HTML-entity-encoded (sometimes doubly);
			// the model only decodes once, so take the fully-decoded value from the repo.
			if (!empty($row['building_id'])) {
				$result['building_name'] = $this->repo->fetchBuildingName((int) $row['building_id']);
			}

			// System-wide terms config
			$bookingConfig = $this->repo->fetchBookingConfig();
			$result['application_terms'] = $bookingConfig['application_terms'] ?? '';
			$result['activate_application_articles'] = !empty($bookingConfig['activate_application_articles']);

			// Regulation documents for terms tab
			$resourceIds = array_column($resources, 'id');
			$result['regulation_documents'] = !empty($row['building_id'])
				? $this->repo->fetchRegulationDocuments((int) $row['building_id'], $resourceIds)
				: [];

			// Toolbar metadata
			$isCaseOfficer = (int) ($row['case_officer_id'] ?? 0) === $this->currentAccountId;
			$hasCaseOfficer = !empty($row['case_officer_id']);
			$userSettings = Settings::getInstance()->get('user');
			$messengerEnabled = !empty($userSettings['apps']['messenger']['enabled']);
			$status = $row['status'] ?? '';

			// External archive: check config + user preference
			$archiveMethod = $this->repo->fetchExternalArchiveMethod();
			$archiveUserId = $userSettings['preferences']['common']['archive_user_id'] ?? '';
			$externalArchive = !empty($archiveUserId) ? $archiveMethod : '';

			// Edit URL: always uses current app's own ID (matches legacy edit_link)
			$editUrl = '/?menuaction=booking.uiapplication.edit&id=' . $id;

			// Hospitality orders awaiting a decision, counted across the same
			// related applications as num_associations — the orders tab lists the
			// whole group, so the accept gate has to consider the whole group too.
			//
			// Gated on the SAME expression the view uses for enable_hospitality
			// (ApplicationViewController::show). Deliberately not stricter: when
			// hospitality is off there is no orders tab, so a leftover pending row
			// would block Accept with no interface anywhere to clear it.
			if (!empty($bookingConfig['enable_hospitality'])) {
				try {
					$hospitalityPending = $this->repo->countPendingHospitalityOrders($relatedInfo['application_ids']);
				} catch (\Throwable $e) {
					// The count could not be computed. Treat unknown as blocking, the
					// same way acceptApplication does, so the toolbar never offers an
					// Accept the endpoint would refuse. This is a sentinel rather than
					// a measurement — the interface renders a fixed label for this
					// state and never prints the number itself. The page keeps
					// rendering: a tab-level count must not take out the whole view.
					$hospitalityPending = 1;
				}
			} else {
				$hospitalityPending = 0;
			}

			$result['toolbar'] = [
				'case_officer_is_current_user' => $isCaseOfficer,
				'has_case_officer'             => $hasCaseOfficer,
				'messenger_enabled'            => $messengerEnabled,
				'show_accept'                  => in_array($status, ['PENDING', 'REJECTED', 'NEWPARTIAL1']),
				'num_associations'             => $app->num_associations,
				'num_own_associations'         => $ownAssociations,
				'hospitality_orders_pending'   => $hospitalityPending,
				'show_reject'                  => $status !== 'REJECTED',
				'display_in_dashboard'         => (int) ($row['display_in_dashboard'] ?? 1),
				'show_edit_selection'           => $relatedInfo['total_count'] > 1,
				'parent_id'                    => $relatedInfo['parent_id'] ?? $id,
				'external_archive'             => $externalArchive,
				'external_archive_key'         => $row['external_archive_key'] ?? '',
				'export_pdf_url'               => '/?menuaction=booking.uiapplication.export_pdf&id=' . $id,
				'edit_url'                     => $editUrl,
				'edit_invoicing_url'           => '/?menuaction=booking.uiapplication.edit&id=' . $id
					. '&selected_app_id=' . ($relatedInfo['parent_id'] ?? $id) . '&only_invoicing=1',
				'dashboard_url'                => '/?menuaction=booking.uidashboard.index',
				'applications_url'             => '/?menuaction=booking.uiapplication.index',
			];

			return ResponseHelper::sendJSONResponse($result, 200, $response);

		} catch (Exception $e) {
			return ResponseHelper::sendErrorResponse(
				['error' => 'Error loading application: ' . $e->getMessage()],
				500
			);
		}
	}

	// ── POST /booking/applications/{id}/assign ──────────────────────────

	/**
	 * @OA\Post(
	 *     path="/booking/applications/{id}/assign",
	 *     summary="Assign current user as case officer",
	 *     tags={"Applications"},
	 *     @OA\Parameter(name="id", in="path", required=true, description="Application ID", @OA\Schema(type="integer")),
	 *     @OA\Response(
	 *         response=200,
	 *         description="Assignment successful",
	 *         @OA\JsonContent(@OA\Property(property="status", type="string", example="ok"))
	 *     ),
	 *     @OA\Response(response=400, description="Missing application ID"),
	 *     @OA\Response(response=404, description="Application not found"),
	 *     @OA\Response(response=500, description="Server error")
	 * )
	 */
	public function assign(Request $request, Response $response, array $args): Response
	{
		$id = $this->getApplicationId($args);
		if (!$id) {
			return ResponseHelper::sendErrorResponse(['error' => 'Missing application ID'], 400);
		}

		try {
			$this->service->assignCurrentUser($id, $this->currentAccountId);
			return ResponseHelper::sendJSONResponse(['status' => 'ok'], 200, $response);
		} catch (RuntimeException $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], $this->httpCode($e));
		} catch (Exception $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], 500);
		}
	}

	// ── POST /booking/applications/{id}/toggle-dashboard ─────────────────

	/**
	 * @OA\Post(
	 *     path="/booking/applications/{id}/toggle-dashboard",
	 *     summary="Toggle display_in_dashboard flag",
	 *     tags={"Applications"},
	 *     @OA\Parameter(name="id", in="path", required=true, description="Application ID", @OA\Schema(type="integer")),
	 *     @OA\Response(
	 *         response=200,
	 *         description="Toggle successful",
	 *         @OA\JsonContent(
	 *             @OA\Property(property="status", type="string", example="ok"),
	 *             @OA\Property(property="display_in_dashboard", type="integer", example=0)
	 *         )
	 *     ),
	 *     @OA\Response(response=400, description="Missing application ID"),
	 *     @OA\Response(response=403, description="Not the assigned case officer"),
	 *     @OA\Response(response=404, description="Application not found"),
	 *     @OA\Response(response=500, description="Server error")
	 * )
	 */
	public function toggleDashboard(Request $request, Response $response, array $args): Response
	{
		$id = $this->getApplicationId($args);
		if (!$id) {
			return ResponseHelper::sendErrorResponse(['error' => 'Missing application ID'], 400);
		}

		try {
			$newValue = $this->service->toggleDashboard($id, $this->currentAccountId);
			return ResponseHelper::sendJSONResponse([
				'status' => 'ok',
				'display_in_dashboard' => $newValue,
			], 200, $response);
		} catch (RuntimeException $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], $this->httpCode($e));
		} catch (Exception $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], 500);
		}
	}

	// ── POST /booking/applications/{id}/unassign ────────────────────────

	/**
	 * @OA\Post(
	 *     path="/booking/applications/{id}/unassign",
	 *     summary="Unassign current user as case officer",
	 *     tags={"Applications"},
	 *     @OA\Parameter(name="id", in="path", required=true, description="Application ID", @OA\Schema(type="integer")),
	 *     @OA\Response(
	 *         response=200,
	 *         description="Unassignment successful",
	 *         @OA\JsonContent(@OA\Property(property="status", type="string", example="ok"))
	 *     ),
	 *     @OA\Response(response=400, description="Missing application ID"),
	 *     @OA\Response(response=403, description="Not the assigned case officer"),
	 *     @OA\Response(response=404, description="Application not found"),
	 *     @OA\Response(response=500, description="Server error")
	 * )
	 */
	public function unassign(Request $request, Response $response, array $args): Response
	{
		$id = $this->getApplicationId($args);
		if (!$id) {
			return ResponseHelper::sendErrorResponse(['error' => 'Missing application ID'], 400);
		}

		try {
			$this->service->unassignCurrentUser($id, $this->currentAccountId);
			return ResponseHelper::sendJSONResponse(['status' => 'ok'], 200, $response);
		} catch (RuntimeException $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], $this->httpCode($e));
		} catch (Exception $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], 500);
		}
	}

	// ── GET /booking/applications/{id}/dates ───────────────────────────

	/**
	 * @OA\Get(
	 *     path="/booking/applications/{id}/dates",
	 *     summary="Get application dates with collision info",
	 *     description="collision: any active element overlaps the requested time, the application's own included. associations: the application's elements placed on the row, also after their time was changed. collision_foreign / collision_foreign_details: active elements other than the row's own that overlap what the row holds (its active elements' times, else the requested time). holds_slot: the row's application holds the requested time against citizens' timeslot bookings (active, not rejected or cancelled, on a resource taking timeslot bookings). competing_applications: other submitted applications holding an overlapping time (id, status, applicant, from_, to_). cart_holds: times other sessions hold in a cart, not submitted (from_, to_).",
	 *     tags={"Applications"},
	 *     @OA\Parameter(name="id", in="path", required=true, description="Application ID", @OA\Schema(type="integer")),
	 *     @OA\Response(
	 *         response=200,
	 *         description="List of dates with resource, placed element and collision data",
	 *         @OA\JsonContent(type="array", @OA\Items(type="object"))
	 *     ),
	 *     @OA\Response(response=400, description="Missing application ID"),
	 *     @OA\Response(response=500, description="Server error")
	 * )
	 */
	public function showDates(Request $request, Response $response, array $args): Response
	{
		$id = $this->getApplicationId($args);
		if (!$id) {
			return ResponseHelper::sendErrorResponse(['error' => 'Missing application ID'], 400);
		}

		try {
			$relatedInfo = $this->repo->getRelatedApplications($id);
			$combinedDates = [];

			foreach ($relatedInfo['application_ids'] as $appId) {
				$app = $this->repo->getById($appId);
				if (!$app) continue;

				$dates = $this->repo->fetchDates($appId);
				$resources = $this->repo->fetchResources($appId);
				$resourceIds = array_column($resources, 'id');
				$resourceNameMap = $this->repo->getResourceNames($resourceIds);
				$placedRows = $this->service->placeDateElements($appId, $dates, $resourceIds);

				foreach ($dates as $date) {
					$collision = $this->repo->hasCollision($resourceIds, $date['from_'], $date['to_']);
					$placed = $placedRows[(int) $date['id']];
					$dateModel = new Date($date);
					$serialized = $dateModel->serialize();
					$serialized['resources'] = $resourceIds;
					$serialized['resource_names'] = implode(', ', array_intersect_key($resourceNameMap, array_flip($resourceIds)));
					$serialized['application_id'] = $appId;
					$serialized['application_name'] = $app['name'] ?? '';
					// Any active element on the requested time, the application's own included
					$serialized['collision'] = $collision;
					// The row's own elements, and what else collides with what the row holds
					$serialized['associations'] = $placed['associations'];
					$serialized['collision_foreign'] = !empty($placed['collision_foreign_details']);
					$serialized['collision_foreign_details'] = $placed['collision_foreign_details'];
					// Applications holding the requested time: this one, others, and carts (display only)
					$holds = $this->service->slotApplicationHolds($app, $resources, $date['from_'], $date['to_']);
					$serialized['holds_slot'] = $holds['holds_slot'];
					$serialized['competing_applications'] = $holds['competing_applications'];
					$serialized['cart_holds'] = $holds['cart_holds'];
					$combinedDates[] = $serialized;
				}
			}

			usort($combinedDates, fn($a, $b) => strtotime($a['from_']) - strtotime($b['from_']));

			return ResponseHelper::sendJSONResponse($combinedDates, 200, $response);
		} catch (Exception $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], 500);
		}
	}

	// ── GET /booking/applications/{id}/resources ───────────────────────

	/**
	 * @OA\Get(
	 *     path="/booking/applications/{id}/resources",
	 *     summary="Get application resources",
	 *     tags={"Applications"},
	 *     @OA\Parameter(name="id", in="path", required=true, description="Application ID", @OA\Schema(type="integer")),
	 *     @OA\Response(
	 *         response=200,
	 *         description="List of resources",
	 *         @OA\JsonContent(
	 *             type="array",
	 *             @OA\Items(
	 *                 @OA\Property(property="id", type="integer"),
	 *                 @OA\Property(property="name", type="string")
	 *             )
	 *         )
	 *     ),
	 *     @OA\Response(response=400, description="Missing application ID"),
	 *     @OA\Response(response=500, description="Server error")
	 * )
	 */
	public function showResources(Request $request, Response $response, array $args): Response
	{
		$id = $this->getApplicationId($args);
		if (!$id) {
			return ResponseHelper::sendErrorResponse(['error' => 'Missing application ID'], 400);
		}

		try {
			$relatedInfo = $this->repo->getRelatedApplications($id);
			$allResourceIds = [];
			foreach ($relatedInfo['application_ids'] as $appId) {
				$resources = $this->repo->fetchResources($appId);
				foreach ($resources as $r) {
					if (!in_array((int) $r['id'], $allResourceIds)) {
						$allResourceIds[] = (int) $r['id'];
					}
				}
			}
			$nameMap = $this->repo->getResourceNames($allResourceIds);
			$result = array_map(fn($rid) => ['id' => $rid, 'name' => $nameMap[$rid] ?? ''], $allResourceIds);

			return ResponseHelper::sendJSONResponse($result, 200, $response);
		} catch (Exception $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], 500);
		}
	}

	// ── GET /booking/applications/{id}/agegroups ───────────────────────

	/**
	 * @OA\Get(
	 *     path="/booking/applications/{id}/agegroups",
	 *     summary="Get application agegroups",
	 *     tags={"Applications"},
	 *     @OA\Parameter(name="id", in="path", required=true, description="Application ID", @OA\Schema(type="integer")),
	 *     @OA\Response(
	 *         response=200,
	 *         description="List of agegroups",
	 *         @OA\JsonContent(type="array", @OA\Items(type="object"))
	 *     ),
	 *     @OA\Response(response=400, description="Missing application ID"),
	 *     @OA\Response(response=500, description="Server error")
	 * )
	 */
	public function showAgegroups(Request $request, Response $response, array $args): Response
	{
		$id = $this->getApplicationId($args);
		if (!$id) {
			return ResponseHelper::sendErrorResponse(['error' => 'Missing application ID'], 400);
		}

		try {
			$relatedInfo = $this->repo->getRelatedApplications($id);

			if ($relatedInfo['total_count'] <= 1) {
				// Single application — flat array (backwards compatible)
				return ResponseHelper::sendJSONResponse($this->repo->fetchAgegroups($id), 200, $response);
			}

			// Combined: return per-app agegroups with dates
			$perApp = [];
			foreach ($relatedInfo['application_ids'] as $appId) {
				$row = $this->repo->getById($appId);
				$dates = $this->repo->fetchDates($appId);
				$perApp[] = [
					'application_id'   => $appId,
					'application_name' => $row['name'] ?? '',
					'dates'            => $dates,
					'agegroups'        => $this->repo->fetchAgegroups($appId),
				];
			}

			// Check if all apps have identical agegroup data
			$fingerprints = array_map(function ($entry) {
				return json_encode($entry['agegroups']);
			}, $perApp);
			$allSame = count(array_unique($fingerprints)) === 1;

			return ResponseHelper::sendJSONResponse([
				'combined' => true,
				'all_same' => $allSame,
				'per_app'  => $perApp,
			], 200, $response);
		} catch (Exception $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], 500);
		}
	}

	// ── GET /booking/applications/{id}/audience ────────────────────────

	/**
	 * @OA\Get(
	 *     path="/booking/applications/{id}/audience",
	 *     summary="Get application target audience data",
	 *     tags={"Applications"},
	 *     @OA\Parameter(name="id", in="path", required=true, description="Application ID", @OA\Schema(type="integer")),
	 *     @OA\Response(
	 *         response=200,
	 *         description="Selected and available audiences",
	 *         @OA\JsonContent(
	 *             @OA\Property(property="selected", type="array", @OA\Items(type="integer")),
	 *             @OA\Property(property="available", type="array", @OA\Items(type="object"))
	 *         )
	 *     ),
	 *     @OA\Response(response=400, description="Missing application ID"),
	 *     @OA\Response(response=500, description="Server error")
	 * )
	 */
	public function showAudience(Request $request, Response $response, array $args): Response
	{
		$id = $this->getApplicationId($args);
		if (!$id) {
			return ResponseHelper::sendErrorResponse(['error' => 'Missing application ID'], 400);
		}

		try {
			$audienceIds = $this->repo->fetchTargetAudienceIds($id);
			$allAudiences = $this->repo->fetchAllAudiences();
			return ResponseHelper::sendJSONResponse([
				'selected'  => $audienceIds,
				'available' => $allAudiences,
			], 200, $response);
		} catch (Exception $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], 500);
		}
	}

	// ── GET /booking/applications/{id}/comments ────────────────────────

	/**
	 * @OA\Get(
	 *     path="/booking/applications/{id}/comments",
	 *     summary="Get application comments",
	 *     tags={"Applications"},
	 *     @OA\Parameter(name="id", in="path", required=true, description="Application ID", @OA\Schema(type="integer")),
	 *     @OA\Response(
	 *         response=200,
	 *         description="List of comments",
	 *         @OA\JsonContent(type="array", @OA\Items(type="object"))
	 *     ),
	 *     @OA\Response(response=400, description="Missing application ID"),
	 *     @OA\Response(response=500, description="Server error")
	 * )
	 */
	public function showComments(Request $request, Response $response, array $args): Response
	{
		$id = $this->getApplicationId($args);
		if (!$id) {
			return ResponseHelper::sendErrorResponse(['error' => 'Missing application ID'], 400);
		}

		try {
			$rows = $this->repo->fetchComments($id);
			$comments = array_map(fn($row) => (new ApplicationComment($row))->serialize(), $rows);
			return ResponseHelper::sendJSONResponse($this->withCateringHistory($id, $comments), 200, $response);
		} catch (Exception $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], 500);
		}
	}

	/**
	 * GH #1425 S4: one «Historikk» line per catering change the applicant made from Min side, read
	 * from the orders' case entries and shown among the comments («Bevertning lagt til — Kantina,
	 * 4. juni 2029 kl. 15:00. Endret av søker.»), in the officer's language.
	 *
	 * READ-SIDE only: nothing is written to bb_application_comment, so this stays on the officer's
	 * page — that table is also listed on the applicant's legacy page and counted by
	 * getCommentStats. Anything that goes wrong here leaves the comments as they were.
	 */
	private function withCateringHistory(int $applicationId, array $comments): array
	{
		try {
			$rows = (new HospitalityOrderRepository())->getApplicantChangesByApplication($applicationId);
			if ($rows === []) {
				return $comments;
			}
			$lang = (new TranslationLangSwitch())->current();
			return CateringChangeText::mergeHistory($comments, CateringChangeText::historyItems($rows, $lang));
		} catch (\Throwable $e) {
			error_log("Catering history left out of application {$applicationId}'s comments: " . $e->getMessage());
			return $comments;
		}
	}

	// ── GET /booking/applications/{id}/internal-notes ──────────────────

	/**
	 * @OA\Get(
	 *     path="/booking/applications/{id}/internal-notes",
	 *     summary="Get application internal notes",
	 *     tags={"Applications"},
	 *     @OA\Parameter(name="id", in="path", required=true, description="Application ID", @OA\Schema(type="integer")),
	 *     @OA\Response(
	 *         response=200,
	 *         description="List of internal notes",
	 *         @OA\JsonContent(type="array", @OA\Items(type="object"))
	 *     ),
	 *     @OA\Response(response=400, description="Missing application ID"),
	 *     @OA\Response(response=500, description="Server error")
	 * )
	 */
	public function showInternalNotes(Request $request, Response $response, array $args): Response
	{
		$id = $this->getApplicationId($args);
		if (!$id) {
			return ResponseHelper::sendErrorResponse(['error' => 'Missing application ID'], 400);
		}

		try {
			return ResponseHelper::sendJSONResponse($this->repo->fetchInternalNotes($id), 200, $response);
		} catch (Exception $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], 500);
		}
	}

	// ── GET /booking/applications/{id}/documents ───────────────────────

	/**
	 * @OA\Get(
	 *     path="/booking/applications/{id}/documents",
	 *     summary="Get application documents",
	 *     tags={"Applications"},
	 *     @OA\Parameter(name="id", in="path", required=true, description="Application ID", @OA\Schema(type="integer")),
	 *     @OA\Response(
	 *         response=200,
	 *         description="List of documents",
	 *         @OA\JsonContent(type="array", @OA\Items(ref="#/components/schemas/Document"))
	 *     ),
	 *     @OA\Response(response=400, description="Missing application ID"),
	 *     @OA\Response(response=500, description="Server error")
	 * )
	 */
	public function showDocuments(Request $request, Response $response, array $args): Response
	{
		$id = $this->getApplicationId($args);
		if (!$id) {
			return ResponseHelper::sendErrorResponse(['error' => 'Missing application ID'], 400);
		}

		try {
			$rows = $this->repo->fetchDocuments($id);
			$documents = array_map(function ($row) {
				return $this->documentJson(new Document($row, Document::OWNER_APPLICATION));
			}, $rows);
			return ResponseHelper::sendJSONResponse($documents, 200, $response);
		} catch (Exception $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], 500);
		}
	}

	/**
	 * A document as the documents list returns it, with its download link.
	 */
	private function documentJson(Document $document): array
	{
		$doc = $document->serialize();
		$doc['download_url'] = '/?menuaction=booking.uidocument_application.download&id=' . $document->id;
		return $doc;
	}

	/**
	 * Log a failed document request to phpgw_log. The response only says that it
	 * failed: the message, file and trace stay on the server.
	 */
	private function logDocumentError(\Throwable $e): void
	{
		$log = new Log();
		$log->fatal([
			'text' => get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString(),
			'file' => $e->getFile(),
			'line' => $e->getLine(),
		]);
	}

	/**
	 * @OA\Post(
	 *     path="/booking/applications/{id}/documents",
	 *     summary="Upload an attachment to the application (case officer only)",
	 *     tags={"Applications"},
	 *     @OA\Parameter(name="id", in="path", required=true, description="Application ID", @OA\Schema(type="integer")),
	 *     @OA\RequestBody(
	 *         required=true,
	 *         @OA\MediaType(
	 *             mediaType="multipart/form-data",
	 *             @OA\Schema(required={"file"}, @OA\Property(property="file", type="string", format="binary"))
	 *         )
	 *     ),
	 *     @OA\Response(response=201, description="Stored: {document}", @OA\JsonContent(type="object")),
	 *     @OA\Response(response=403, description="Not the case officer"),
	 *     @OA\Response(response=404, description="Application not found"),
	 *     @OA\Response(response=422, description="Refused: {errors: {file: [message]}}")
	 * )
	 */
	public function uploadDocument(Request $request, Response $response, array $args): Response
	{
		// The gate is inside the try: an Error in it must get the JSON 500, not the global handler's HTML 200.
		try {
			$app = $this->caseOfficerApplication($args, 'upload attachments');
			if ($app instanceof Response) {
				return $app;
			}

			$file = $request->getUploadedFiles()['file'] ?? null;
			if (!$file instanceof UploadedFileInterface) {
				return ResponseHelper::sendJSONResponse(['errors' => ['file' => [lang('booking.Missing file for document')]]], 422, $response);
			}

			$documents = new DocumentService(Document::OWNER_APPLICATION);
			$result = $documents->storeUploads((int) $app['id'], [$file]);
			if (!empty($result['errors'])) {
				return ResponseHelper::sendJSONResponse(['errors' => ['file' => $result['errors']]], 422, $response);
			}
			$document = $documents->getDocumentById($result['ids'][0]);
			return ResponseHelper::sendJSONResponse(['document' => $this->documentJson($document)], 201, $response);
		} catch (\Throwable $e) {
			$this->logDocumentError($e);
			return ResponseHelper::sendErrorResponse(['error' => lang('booking.attachment_upload_failed')], 500);
		}
	}

	/**
	 * @OA\Delete(
	 *     path="/booking/applications/{id}/documents/{docId}",
	 *     summary="Delete an attachment of the application (case officer only)",
	 *     tags={"Applications"},
	 *     @OA\Parameter(name="id", in="path", required=true, description="Application ID", @OA\Schema(type="integer")),
	 *     @OA\Parameter(name="docId", in="path", required=true, description="Document ID", @OA\Schema(type="integer")),
	 *     @OA\Response(response=204, description="Deleted"),
	 *     @OA\Response(response=403, description="Not the case officer"),
	 *     @OA\Response(response=404, description="Application, or a document of it, not found")
	 * )
	 */
	public function deleteDocument(Request $request, Response $response, array $args): Response
	{
		// The gate is inside the try, as in uploadDocument.
		try {
			$app = $this->caseOfficerApplication($args, 'delete attachments');
			if ($app instanceof Response) {
				return $app;
			}

			$documents = new DocumentService(Document::OWNER_APPLICATION);
			$document = $documents->getDocumentById((int) ($args['docId'] ?? 0));
			// Only a document of THIS application: the id in the path must not reach another one's.
			if (!$document || (int) $document->owner_id !== (int) $app['id']) {
				return ResponseHelper::sendErrorResponse(['error' => 'Document not found'], 404);
			}
			$documents->deleteDocument((int) $document->id);
			return $response->withStatus(204);
		} catch (\Throwable $e) {
			$this->logDocumentError($e);
			return ResponseHelper::sendErrorResponse(['error' => lang('booking.attachment_delete_failed')], 500);
		}
	}

	// ── GET /booking/applications/{id}/orders ──────────────────────────

	/**
	 * @OA\Get(
	 *     path="/booking/applications/{id}/orders",
	 *     summary="Get application purchase orders",
	 *     tags={"Applications"},
	 *     @OA\Parameter(name="id", in="path", required=true, description="Application ID", @OA\Schema(type="integer")),
	 *     @OA\Response(
	 *         response=200,
	 *         description="List of purchase orders",
	 *         @OA\JsonContent(type="array", @OA\Items(type="object"))
	 *     ),
	 *     @OA\Response(response=400, description="Missing application ID"),
	 *     @OA\Response(response=500, description="Server error")
	 * )
	 */
	public function showOrders(Request $request, Response $response, array $args): Response
	{
		$id = $this->getApplicationId($args);
		if (!$id) {
			return ResponseHelper::sendErrorResponse(['error' => 'Missing application ID'], 400);
		}

		try {
			$relatedInfo = $this->repo->getRelatedApplications($id);
			$allOrders = [];

			foreach ($relatedInfo['application_ids'] as $appId) {
				$rows = $this->repo->fetchOrders($appId);
				$orders = array_map(fn($row) => (new Order($row))->serialize(), $rows);
				foreach ($orders as &$order) {
					$order['application_id'] = $appId;
				}
				unset($order);
				$allOrders = array_merge($allOrders, $orders);
			}

			return ResponseHelper::sendJSONResponse($allOrders, 200, $response);
		} catch (Exception $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], 500);
		}
	}

	// ── GET /booking/applications/{id}/associations ────────────────────

	/**
	 * @OA\Get(
	 *     path="/booking/applications/{id}/associations",
	 *     summary="Get application associations",
	 *     tags={"Applications"},
	 *     @OA\Parameter(name="id", in="path", required=true, description="Application ID", @OA\Schema(type="integer")),
	 *     @OA\Response(
	 *         response=200,
	 *         description="List of associations",
	 *         @OA\JsonContent(type="array", @OA\Items(type="object"))
	 *     ),
	 *     @OA\Response(response=400, description="Missing application ID"),
	 *     @OA\Response(response=500, description="Server error")
	 * )
	 */
	public function showAssociations(Request $request, Response $response, array $args): Response
	{
		$id = $this->getApplicationId($args);
		if (!$id) {
			return ResponseHelper::sendErrorResponse(['error' => 'Missing application ID'], 400);
		}

		try {
			// Aggregate associations across all related applications (matches legacy)
			$relatedInfo = $this->repo->getRelatedApplications($id);
			$allAssociations = [];
			foreach ($relatedInfo['application_ids'] as $appId) {
				$assocs = $this->repo->fetchAssociations($appId);
				foreach ($assocs as $a) {
					$allAssociations[] = $a;
				}
			}
			return ResponseHelper::sendJSONResponse($allAssociations, 200, $response);
		} catch (Exception $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], 500);
		}
	}

	// ── DELETE /booking/applications/{id}/associations/{assocId} ─────────

	public function deleteAssociation(Request $request, Response $response, array $args): Response
	{
		$id = $this->getApplicationId($args);
		$assocId = (int) ($args['assocId'] ?? 0);
		if (!$id || !$assocId) {
			return ResponseHelper::sendErrorResponse(['error' => 'Missing application or association ID'], 400);
		}

		// Verify case officer
		$app = $this->repo->getById($id);
		if (!$app) {
			return ResponseHelper::sendErrorResponse(['error' => 'Application not found'], 404);
		}
		if ((int) ($app['case_officer_id'] ?? 0) !== $this->currentAccountId) {
			return ResponseHelper::sendErrorResponse(['error' => 'Only the case officer can delete associations'], 403);
		}

		$body = json_decode((string) $request->getBody(), true) ?: [];
		$type = $body['type'] ?? '';
		if (!in_array($type, ['allocation', 'booking', 'event'])) {
			return ResponseHelper::sendErrorResponse(['error' => 'Invalid association type'], 400);
		}

		try {
			// Only an element of this application or a related one, the set the
			// page lists (showAssociations); anything else is not found from here
			$relatedInfo = $this->repo->getRelatedApplications($id);
			$success = $this->repo->deactivateAssociation($type, $assocId, $relatedInfo['application_ids']);
			if (!$success) {
				return ResponseHelper::sendErrorResponse(['error' => 'Association not found'], 404);
			}
			return ResponseHelper::sendJSONResponse(['status' => 'ok'], 200, $response);
		} catch (Exception $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], 500);
		}
	}

	// ── POST /booking/applications/{id}/associations/{assocId}/activate ──

	public function activateAssociation(Request $request, Response $response, array $args): Response
	{
		$id = $this->getApplicationId($args);
		$assocId = (int) ($args['assocId'] ?? 0);
		if (!$id || !$assocId) {
			return ResponseHelper::sendErrorResponse(['error' => 'Missing application or association ID'], 400);
		}

		// Verify case officer
		$app = $this->repo->getById($id);
		if (!$app) {
			return ResponseHelper::sendErrorResponse(['error' => 'Application not found'], 404);
		}
		if ((int) ($app['case_officer_id'] ?? 0) !== $this->currentAccountId) {
			return ResponseHelper::sendErrorResponse(['error' => 'Only the case officer can activate associations'], 403);
		}

		$body = json_decode((string) $request->getBody(), true) ?: [];
		$type = $body['type'] ?? '';
		if (!in_array($type, ['allocation', 'booking', 'event'])) {
			return ResponseHelper::sendErrorResponse(['error' => 'Invalid association type'], 400);
		}

		try {
			// Same scope as deleteAssociation
			$relatedInfo = $this->repo->getRelatedApplications($id);
			$success = $this->repo->reactivateAssociation($type, $assocId, $relatedInfo['application_ids']);
			if (!$success) {
				return ResponseHelper::sendErrorResponse(['error' => 'Association not found'], 404);
			}
			return ResponseHelper::sendJSONResponse(['status' => 'ok'], 200, $response);
		} catch (Exception $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], 500);
		}
	}

	// ── GET /booking/applications/{id}/change-requests ──────────────────

	/**
	 * @OA\Get(
	 *     path="/booking/applications/{id}/change-requests",
	 *     summary="Open requests from the applicant for a new time on an element of the application or of the applications combined with it",
	 *     tags={"Applications"},
	 *     @OA\Parameter(name="id", in="path", required=true, description="Application ID", @OA\Schema(type="integer")),
	 *     @OA\Response(
	 *         response=200,
	 *         description="Open change requests, with element_active, stale (the element's time changed after the request) and price_review (priced per hour)",
	 *         @OA\JsonContent(type="array", @OA\Items(type="object"))
	 *     ),
	 *     @OA\Response(response=400, description="Missing application ID"),
	 *     @OA\Response(response=500, description="Server error")
	 * )
	 */
	public function showChangeRequests(Request $request, Response $response, array $args): Response
	{
		$id = $this->getApplicationId($args);
		if (!$id) {
			return ResponseHelper::sendErrorResponse(['error' => 'Missing application ID'], 400);
		}

		try {
			return ResponseHelper::sendJSONResponse($this->changeRequests()->listOpen($id), 200, $response);
		} catch (\Throwable $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], 500);
		}
	}

	// ── POST /booking/applications/{id}/change-requests/{requestId}/accept ──

	/**
	 * @OA\Post(
	 *     path="/booking/applications/{id}/change-requests/{requestId}/accept",
	 *     summary="Godta endring: move the event to the requested time",
	 *     tags={"Applications"},
	 *     @OA\Parameter(name="id", in="path", required=true, description="Application ID", @OA\Schema(type="integer")),
	 *     @OA\Parameter(name="requestId", in="path", required=true, description="Change request ID", @OA\Schema(type="integer")),
	 *     @OA\Response(response=200, description="The event, its date row and the application's date row hold the new time", @OA\JsonContent(type="object")),
	 *     @OA\Response(response=403, description="Not the case officer"),
	 *     @OA\Response(response=404, description="Application or change request not found"),
	 *     @OA\Response(response=409, description="Refused, nothing written: the request is handled, the event inactive or changed since, or the new time collides"),
	 *     @OA\Response(response=422, description="Not a change of an event")
	 * )
	 */
	public function acceptChangeRequest(Request $request, Response $response, array $args): Response
	{
		$app = $this->caseOfficerApplication($args, 'accept a change');
		if ($app instanceof Response) {
			return $app;
		}

		try {
			$result = $this->changeRequests()->accept((int) $app['id'], (int) ($args['requestId'] ?? 0), $this->currentAccountId);
			return ResponseHelper::sendJSONResponse($result, 200, $response);
		} catch (RuntimeException $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], $this->httpCode($e));
		} catch (\Throwable $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], 500);
		}
	}

	// ── POST /booking/applications/{id}/change-requests/{requestId}/reject ──

	/**
	 * @OA\Post(
	 *     path="/booking/applications/{id}/change-requests/{requestId}/reject",
	 *     summary="Avslå endring: close the request, the element keeps its time",
	 *     tags={"Applications"},
	 *     @OA\Parameter(name="id", in="path", required=true, description="Application ID", @OA\Schema(type="integer")),
	 *     @OA\Parameter(name="requestId", in="path", required=true, description="Change request ID", @OA\Schema(type="integer")),
	 *     @OA\Response(response=200, description="Rejected", @OA\JsonContent(@OA\Property(property="status", type="string", example="ok"))),
	 *     @OA\Response(response=403, description="Not the case officer"),
	 *     @OA\Response(response=404, description="Application or change request not found"),
	 *     @OA\Response(response=409, description="The request is already handled")
	 * )
	 */
	public function rejectChangeRequest(Request $request, Response $response, array $args): Response
	{
		$app = $this->caseOfficerApplication($args, 'reject a change');
		if ($app instanceof Response) {
			return $app;
		}

		try {
			$this->changeRequests()->reject((int) $app['id'], (int) ($args['requestId'] ?? 0), $this->currentAccountId);
			return ResponseHelper::sendJSONResponse(['status' => 'ok'], 200, $response);
		} catch (RuntimeException $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], $this->httpCode($e));
		} catch (\Throwable $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], 500);
		}
	}

	private function changeRequests(): ApplicationChangeRequestService
	{
		return new ApplicationChangeRequestService($this->repo, $this->service);
	}

	// ── GET /booking/applications/{id}/recurring-preview ────────────────

	/**
	 * @OA\Get(
	 *     path="/booking/applications/{id}/recurring-preview",
	 *     summary="Get recurring allocation preview with conflict detection",
	 *     tags={"Applications"},
	 *     @OA\Parameter(name="id", in="path", required=true, description="Application ID", @OA\Schema(type="integer")),
	 *     @OA\Response(
	 *         response=200,
	 *         description="Recurring preview data with items, counts, season info",
	 *         @OA\JsonContent(type="object")
	 *     ),
	 *     @OA\Response(response=400, description="Application has no recurring data"),
	 *     @OA\Response(response=404, description="Application not found"),
	 *     @OA\Response(response=500, description="Server error")
	 * )
	 */
	public function recurringPreview(Request $request, Response $response, array $args): Response
	{
		$id = $this->getApplicationId($args);
		if (!$id) {
			return ResponseHelper::sendErrorResponse(['error' => 'Missing application ID'], 400);
		}

		try {
			$preview = $this->service->generateRecurringPreview($id);
			return ResponseHelper::sendJSONResponse($preview, 200, $response);
		} catch (RuntimeException $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], $this->httpCode($e));
		} catch (Exception $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], 500);
		}
	}

	// ── POST /booking/applications/{id}/create-recurring-allocations ──

	/**
	 * @OA\Post(
	 *     path="/booking/applications/{id}/create-recurring-allocations",
	 *     summary="Create allocations for recurring application dates",
	 *     tags={"Applications"},
	 *     @OA\Parameter(name="id", in="path", required=true, description="Application ID", @OA\Schema(type="integer")),
	 *     @OA\Response(
	 *         response=200,
	 *         description="Creation summary with created/failed lists",
	 *         @OA\JsonContent(type="object")
	 *     ),
	 *     @OA\Response(response=403, description="Not the case officer"),
	 *     @OA\Response(response=404, description="Application not found"),
	 *     @OA\Response(response=500, description="Server error")
	 * )
	 */
	public function createRecurringAllocations(Request $request, Response $response, array $args): Response
	{
		$id = $this->getApplicationId($args);
		if (!$id) {
			return ResponseHelper::sendErrorResponse(['error' => 'Missing application ID'], 400);
		}

		// Verify the current user is the case officer
		$app = $this->repo->getById($id);
		if (!$app) {
			return ResponseHelper::sendErrorResponse(['error' => 'Application not found'], 404);
		}
		if ((int) ($app['case_officer_id'] ?? 0) !== $this->currentAccountId) {
			return ResponseHelper::sendErrorResponse(['error' => 'Only the case officer can create recurring allocations'], 403);
		}

		try {
			$result = $this->service->createRecurringAllocations($id, $this->currentAccountId);
			return ResponseHelper::sendJSONResponse($result, 200, $response);
		} catch (RuntimeException $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], $this->httpCode($e));
		} catch (Exception $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], 500);
		}
	}

	// ── Create modal: org search, seasons, allocation/booking create ────

	/**
	 * The application {id}, or the error response to send when it is missing or
	 * the current user is not its case officer. The create modal's four
	 * endpoints share this one gate.
	 */
	private function caseOfficerApplication(array $args, string $action): array|Response
	{
		$id = $this->getApplicationId($args);
		if (!$id) {
			return ResponseHelper::sendErrorResponse(['error' => 'Missing application ID'], 400);
		}

		$app = $this->repo->getById($id);
		if (!$app) {
			return ResponseHelper::sendErrorResponse(['error' => 'Application not found'], 404);
		}
		if ((int) ($app['case_officer_id'] ?? 0) !== $this->currentAccountId) {
			return ResponseHelper::sendErrorResponse(['error' => 'Only the case officer can ' . $action], 403);
		}

		return $app;
	}

	/**
	 * @OA\Get(
	 *     path="/booking/applications/{id}/organizations",
	 *     summary="Search active organizations for the application's create modal",
	 *     tags={"Applications"},
	 *     @OA\Parameter(name="id", in="path", required=true, description="Application ID", @OA\Schema(type="integer")),
	 *     @OA\Parameter(name="query", in="query", required=true, description="Part of the name or organization number, at least 2 characters", @OA\Schema(type="string")),
	 *     @OA\Parameter(name="limit", in="query", required=false, description="Max results (1-20)", @OA\Schema(type="integer", default=20)),
	 *     @OA\Response(
	 *         response=200,
	 *         description="Matching organizations and the total match count",
	 *         @OA\JsonContent(type="object")
	 *     ),
	 *     @OA\Response(response=403, description="Not the case officer"),
	 *     @OA\Response(response=404, description="Application not found")
	 * )
	 */
	public function searchOrganizations(Request $request, Response $response, array $args): Response
	{
		$app = $this->caseOfficerApplication($args, 'search organizations');
		if ($app instanceof Response) {
			return $app;
		}

		$params = $request->getQueryParams();
		$query = trim((string) ($params['query'] ?? ''));
		if (mb_strlen($query) < 2) {
			return ResponseHelper::sendJSONResponse(['total' => 0, 'results' => []], 200, $response);
		}
		$limit = min(20, max(1, (int) ($params['limit'] ?? 20)));

		try {
			$result = $this->repo->searchOrganizations(mb_substr($query, 0, 100), $limit);
			return ResponseHelper::sendJSONResponse($result, 200, $response);
		} catch (Exception $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], 500);
		}
	}

	/**
	 * @OA\Get(
	 *     path="/booking/applications/{id}/seasons",
	 *     summary="Seasons of the application's building that cover a date",
	 *     tags={"Applications"},
	 *     @OA\Parameter(name="id", in="path", required=true, description="Application ID", @OA\Schema(type="integer")),
	 *     @OA\Parameter(name="date", in="query", required=true, description="Date (Y-m-d)", @OA\Schema(type="string", format="date")),
	 *     @OA\Response(
	 *         response=200,
	 *         description="Covering seasons, newest first",
	 *         @OA\JsonContent(type="array", @OA\Items(type="object"))
	 *     ),
	 *     @OA\Response(response=400, description="Invalid date"),
	 *     @OA\Response(response=403, description="Not the case officer"),
	 *     @OA\Response(response=404, description="Application not found")
	 * )
	 */
	public function showSeasons(Request $request, Response $response, array $args): Response
	{
		$app = $this->caseOfficerApplication($args, 'list seasons');
		if ($app instanceof Response) {
			return $app;
		}

		$date = (string) ($request->getQueryParams()['date'] ?? '');
		$parsed = \DateTime::createFromFormat('!Y-m-d', $date);
		if (!$parsed || $parsed->format('Y-m-d') !== $date) {
			return ResponseHelper::sendErrorResponse(['error' => 'date must be Y-m-d'], 400);
		}

		$buildingId = (int) ($app['building_id'] ?? 0);
		if (!$buildingId) {
			return ResponseHelper::sendJSONResponse([], 200, $response);
		}

		try {
			$seasons = $this->repo->fetchSeasonsCovering($buildingId, $date);
			return ResponseHelper::sendJSONResponse($seasons, 200, $response);
		} catch (Exception $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], 500);
		}
	}

	/**
	 * The fields an officer sets in the create modal. Everything else the
	 * create needs (application, building, activity, audience, agegroups) is
	 * taken from the application server-side, never from the request.
	 */
	private function createInput(Request $request, string $type): array
	{
		$body = json_decode((string) $request->getBody(), true);
		if (!is_array($body)) {
			$body = [];
		}

		$resourceIds = array_map('intval', (array) ($body['resource_ids'] ?? []));
		$input = [
			'organization_id' => (int) ($body['organization_id'] ?? 0),
			'season_id'       => (int) ($body['season_id'] ?? 0),
			'from_'           => trim((string) ($body['from_'] ?? '')),
			'to_'             => trim((string) ($body['to_'] ?? '')),
			'resource_ids'    => array_values(array_unique(array_filter($resourceIds, fn (int $r): bool => $r > 0))),
			'cost'            => (float) ($body['cost'] ?? 0),
		];

		if ($type === 'booking') {
			$input['group_id'] = (int) ($body['group_id'] ?? 0);
		} else {
			$input['skip_bas'] = empty($body['skip_bas']) ? 0 : 1;
			$input['additional_invoice_information'] = Sanitizer::clean_value((string) ($body['additional_invoice_information'] ?? ''), 'string');
		}

		return $input;
	}

	/**
	 * A create result: 201 with {id, type, edit_url}, or 422 with {errors} when
	 * the service refused it.
	 */
	private function createResponse(array $result, Response $response): Response
	{
		if (!empty($result['errors'])) {
			return ResponseHelper::sendJSONResponse($result, 422, $response);
		}
		return ResponseHelper::sendJSONResponse($result, 201, $response);
	}

	/**
	 * @OA\Post(
	 *     path="/booking/applications/{id}/allocations",
	 *     summary="Create an allocation for a date of the application",
	 *     tags={"Applications"},
	 *     @OA\Parameter(name="id", in="path", required=true, description="Application ID (the date's own application in a combined cart)", @OA\Schema(type="integer")),
	 *     @OA\RequestBody(
	 *         required=true,
	 *         @OA\JsonContent(
	 *             required={"organization_id", "season_id", "from_", "to_", "resource_ids"},
	 *             @OA\Property(property="organization_id", type="integer"),
	 *             @OA\Property(property="season_id", type="integer"),
	 *             @OA\Property(property="from_", type="string", format="date-time"),
	 *             @OA\Property(property="to_", type="string", format="date-time"),
	 *             @OA\Property(property="resource_ids", type="array", @OA\Items(type="integer")),
	 *             @OA\Property(property="cost", type="number"),
	 *             @OA\Property(property="skip_bas", type="integer"),
	 *             @OA\Property(property="additional_invoice_information", type="string")
	 *         )
	 *     ),
	 *     @OA\Response(response=201, description="Created: {id, type, edit_url}", @OA\JsonContent(type="object")),
	 *     @OA\Response(response=403, description="Not the case officer"),
	 *     @OA\Response(response=404, description="Application not found"),
	 *     @OA\Response(response=422, description="Refused: {errors}")
	 * )
	 */
	public function createAllocation(Request $request, Response $response, array $args): Response
	{
		$app = $this->caseOfficerApplication($args, 'create allocations');
		if ($app instanceof Response) {
			return $app;
		}

		try {
			$result = $this->service->createAllocationForApplication((int) $app['id'], $this->currentAccountId, $this->createInput($request, 'allocation'));
			return $this->createResponse($result, $response);
		} catch (RuntimeException $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], $this->httpCode($e));
		} catch (Exception $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], 500);
		}
	}

	/**
	 * @OA\Post(
	 *     path="/booking/applications/{id}/bookings",
	 *     summary="Create a booking (interntildeling) for a date of the application",
	 *     tags={"Applications"},
	 *     @OA\Parameter(name="id", in="path", required=true, description="Application ID (the date's own application in a combined cart)", @OA\Schema(type="integer")),
	 *     @OA\RequestBody(
	 *         required=true,
	 *         @OA\JsonContent(
	 *             required={"organization_id", "group_id", "season_id", "from_", "to_", "resource_ids"},
	 *             @OA\Property(property="organization_id", type="integer"),
	 *             @OA\Property(property="group_id", type="integer"),
	 *             @OA\Property(property="season_id", type="integer"),
	 *             @OA\Property(property="from_", type="string", format="date-time"),
	 *             @OA\Property(property="to_", type="string", format="date-time"),
	 *             @OA\Property(property="resource_ids", type="array", @OA\Items(type="integer")),
	 *             @OA\Property(property="cost", type="number")
	 *         )
	 *     ),
	 *     @OA\Response(response=201, description="Created: {id, type, edit_url}", @OA\JsonContent(type="object")),
	 *     @OA\Response(response=403, description="Not the case officer"),
	 *     @OA\Response(response=404, description="Application not found"),
	 *     @OA\Response(response=422, description="Refused: {errors}")
	 * )
	 */
	public function createBooking(Request $request, Response $response, array $args): Response
	{
		$app = $this->caseOfficerApplication($args, 'create bookings');
		if ($app instanceof Response) {
			return $app;
		}

		try {
			$result = $this->service->createBookingForApplication((int) $app['id'], $this->currentAccountId, $this->createInput($request, 'booking'));
			return $this->createResponse($result, $response);
		} catch (RuntimeException $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], $this->httpCode($e));
		} catch (Exception $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], 500);
		}
	}

	// ── POST /booking/applications/{id}/comment ────────────────────────

	public function addComment(Request $request, Response $response, array $args): Response
	{
		$id = $this->getApplicationId($args);
		if (!$id) {
			return ResponseHelper::sendErrorResponse(['error' => 'Missing application ID'], 400);
		}

		$body = json_decode((string) $request->getBody(), true) ?: [];
		$comment = trim($body['comment'] ?? '');
		if ($comment === '') {
			return ResponseHelper::sendErrorResponse(['error' => 'Comment is required'], 400);
		}

		// Verify case officer
		$app = $this->repo->getById($id);
		if (!$app) {
			return ResponseHelper::sendErrorResponse(['error' => 'Application not found'], 404);
		}
		if ((int) ($app['case_officer_id'] ?? 0) !== $this->currentAccountId) {
			return ResponseHelper::sendErrorResponse(['error' => 'Only the case officer can reply'], 403);
		}

		// A reply on one element of the application (ref #1392); the service refuses a
		// half reference or an element of another application with a 400.
		$elementType = $body['element_type'] ?? null;
		$elementId = $body['element_id'] ?? null;
		if (($elementType !== null && !is_string($elementType)) || ($elementId !== null && !is_numeric($elementId))) {
			return ResponseHelper::sendErrorResponse(['error' => 'Invalid element reference'], 400);
		}

		try {
			$this->service->addComment($id, $this->currentAccountId, $comment, $elementType, $elementId !== null ? (int) $elementId : null);
			return ResponseHelper::sendJSONResponse(['status' => 'ok'], 200, $response);
		} catch (RuntimeException $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], $this->httpCode($e));
		} catch (Exception $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], 500);
		}
	}

	// ── POST /booking/applications/{id}/internal-note ───────────────────

	public function addInternalNote(Request $request, Response $response, array $args): Response
	{
		$id = $this->getApplicationId($args);
		if (!$id) {
			return ResponseHelper::sendErrorResponse(['error' => 'Missing application ID'], 400);
		}

		$body = json_decode((string) $request->getBody(), true) ?: [];
		$content = trim($body['content'] ?? '');
		if ($content === '') {
			return ResponseHelper::sendErrorResponse(['error' => 'Content is required'], 400);
		}

		// Verify case officer
		$app = $this->repo->getById($id);
		if (!$app) {
			return ResponseHelper::sendErrorResponse(['error' => 'Application not found'], 404);
		}
		if ((int) ($app['case_officer_id'] ?? 0) !== $this->currentAccountId) {
			return ResponseHelper::sendErrorResponse(['error' => 'Only the case officer can add notes'], 403);
		}

		try {
			$this->service->addInternalNote($id, $this->currentAccountId, $content);
			return ResponseHelper::sendJSONResponse(['status' => 'ok'], 200, $response);
		} catch (RuntimeException $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], $this->httpCode($e));
		} catch (Exception $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], 500);
		}
	}

	// ── POST /booking/applications/{id}/accept ──────────────────────────

	public function accept(Request $request, Response $response, array $args): Response
	{
		$id = $this->getApplicationId($args);
		if (!$id) {
			return ResponseHelper::sendErrorResponse(['error' => 'Missing application ID'], 400);
		}

		// Verify case officer
		$app = $this->repo->getById($id);
		if (!$app) {
			return ResponseHelper::sendErrorResponse(['error' => 'Application not found'], 404);
		}
		if ((int) ($app['case_officer_id'] ?? 0) !== $this->currentAccountId) {
			return ResponseHelper::sendErrorResponse(['error' => 'Only the case officer can accept'], 403);
		}

		$body = json_decode((string) $request->getBody(), true) ?: [];
		$message = trim($body['message'] ?? '');
		$sendEmail = !isset($body['send_email']) || $body['send_email'] === true;

		try {
			$result = $this->service->acceptApplication($id, $this->currentAccountId, $message, $sendEmail);
			return ResponseHelper::sendJSONResponse($result, 200, $response);
		} catch (RuntimeException $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], $this->httpCode($e));
		} catch (Exception $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], 500);
		}
	}

	// ── POST /booking/applications/{id}/reject ──────────────────────────

	public function reject(Request $request, Response $response, array $args): Response
	{
		$id = $this->getApplicationId($args);
		if (!$id) {
			return ResponseHelper::sendErrorResponse(['error' => 'Missing application ID'], 400);
		}

		// Verify case officer
		$app = $this->repo->getById($id);
		if (!$app) {
			return ResponseHelper::sendErrorResponse(['error' => 'Application not found'], 404);
		}
		if ((int) ($app['case_officer_id'] ?? 0) !== $this->currentAccountId) {
			return ResponseHelper::sendErrorResponse(['error' => 'Only the case officer can reject'], 403);
		}

		$body = json_decode((string) $request->getBody(), true) ?: [];
		$reason = trim($body['reason'] ?? '');
		if ($reason === '') {
			return ResponseHelper::sendErrorResponse(['error' => 'Rejection reason is required'], 400);
		}
		$sendEmail = !isset($body['send_email']) || $body['send_email'] === true;
		// `single` rejects only this application (no cascade to combined-cart siblings).
		$cascade = empty($body['single']);

		try {
			$this->service->rejectApplication($id, $this->currentAccountId, $reason, $sendEmail, $cascade);
			return ResponseHelper::sendJSONResponse(['status' => 'ok'], 200, $response);
		} catch (RuntimeException $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], $this->httpCode($e));
		} catch (Exception $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], 500);
		}
	}

	// ── POST /booking/applications/{id}/message ─────────────────────────

	public function sendMessage(Request $request, Response $response, array $args): Response
	{
		$id = $this->getApplicationId($args);
		if (!$id) {
			return ResponseHelper::sendErrorResponse(['error' => 'Missing application ID'], 400);
		}

		$body = json_decode((string) $request->getBody(), true) ?: [];
		$subject = trim($body['subject'] ?? '');
		$content = trim($body['content'] ?? '');
		if ($content === '') {
			return ResponseHelper::sendErrorResponse(['error' => 'Message content is required'], 400);
		}

		try {
			$this->service->sendMessage($id, $this->currentAccountId, $subject, $content);
			return ResponseHelper::sendJSONResponse(['status' => 'ok'], 200, $response);
		} catch (RuntimeException $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], $this->httpCode($e));
		} catch (Exception $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], 500);
		}
	}

	// ── POST /booking/applications/{id}/reassign ────────────────────────

	public function reassign(Request $request, Response $response, array $args): Response
	{
		$id = $this->getApplicationId($args);
		if (!$id) {
			return ResponseHelper::sendErrorResponse(['error' => 'Missing application ID'], 400);
		}

		$body = json_decode((string) $request->getBody(), true) ?: [];
		$newUserId = (int) ($body['user_id'] ?? 0);
		if ($newUserId === 0) {
			return ResponseHelper::sendErrorResponse(['error' => 'User ID is required'], 400);
		}

		try {
			$this->service->reassignCaseOfficer($id, $this->currentAccountId, $newUserId);
			return ResponseHelper::sendJSONResponse(['status' => 'ok'], 200, $response);
		} catch (RuntimeException $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], $this->httpCode($e));
		} catch (Exception $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], 500);
		}
	}

	// ── GET /booking/applications/{id}/related ─────────────────────────

	/**
	 * @OA\Get(
	 *     path="/booking/applications/{id}/related",
	 *     summary="Get related (combined) applications",
	 *     tags={"Applications"},
	 *     @OA\Parameter(name="id", in="path", required=true, description="Application ID", @OA\Schema(type="integer")),
	 *     @OA\Response(
	 *         response=200,
	 *         description="List of related applications with dates and resources",
	 *         @OA\JsonContent(type="array", @OA\Items(type="object"))
	 *     ),
	 *     @OA\Response(response=400, description="Missing application ID"),
	 *     @OA\Response(response=500, description="Server error")
	 * )
	 */
	public function showRelated(Request $request, Response $response, array $args): Response
	{
		$id = $this->getApplicationId($args);
		if (!$id) {
			return ResponseHelper::sendErrorResponse(['error' => 'Missing application ID'], 400);
		}

		try {
			$relatedInfo = $this->repo->getRelatedApplications($id);
			if ($relatedInfo['total_count'] <= 1) {
				return ResponseHelper::sendJSONResponse([], 200, $response);
			}

			$result = [];
			foreach ($relatedInfo['application_ids'] as $appId) {
				$row = $this->repo->getById($appId);
				if (!$row) continue;

				$app = new Application($row);
				$appDates = $this->repo->fetchDates($appId);
				$appResources = $this->repo->fetchResources($appId);

				$serialized = $app->serialize([], true); // short serialization
				$serialized['date_ranges'] = array_map(
					fn($d) => (new Date($d))->serialize(),
					$appDates
				);
				$serialized['resource_names'] = array_column($appResources, 'name');
				$serialized['equipment'] = $row['equipment'] ?? '';
				$serialized['description'] = $row['description'] ?? '';

				$result[] = $serialized;
			}

			return ResponseHelper::sendJSONResponse($result, 200, $response);
		} catch (Exception $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], 500);
		}
	}

	// ── GET /booking/applications/{id}/user-list ───────────────────────

	/**
	 * @OA\Get(
	 *     path="/booking/applications/{id}/user-list",
	 *     summary="Get users available for case officer assignment",
	 *     tags={"Applications"},
	 *     @OA\Parameter(name="id", in="path", required=true, description="Application ID", @OA\Schema(type="integer")),
	 *     @OA\Response(
	 *         response=200,
	 *         description="List of users",
	 *         @OA\JsonContent(type="array", @OA\Items(type="object"))
	 *     ),
	 *     @OA\Response(response=500, description="Server error")
	 * )
	 */
	public function showUserList(Request $request, Response $response, array $args): Response
	{
		try {
			return ResponseHelper::sendJSONResponse($this->repo->fetchUserList(), 200, $response);
		} catch (Exception $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], 500);
		}
	}

	/**
	 * Get active hospitalities that serve any of this application's (or combined group's) resources.
	 */
	public function showHospitalities(Request $request, Response $response, array $args): Response
	{
		$id = $this->getApplicationId($args);
		if (!$id) {
			return ResponseHelper::sendErrorResponse(['error' => 'Missing application ID'], 400);
		}

		try {
			$relatedInfo = $this->repo->getRelatedApplications($id);
			$allResourceIds = [];
			foreach ($relatedInfo['application_ids'] as $appId) {
				foreach ($this->repo->fetchResourceIds($appId) as $rid) {
					if (!in_array($rid, $allResourceIds)) {
						$allResourceIds[] = $rid;
					}
				}
			}

			$hospitalityRepo = new \App\modules\booking\repositories\HospitalityRepository();
			$hospitalities = $hospitalityRepo->getActiveByResourceIds($allResourceIds);

			return ResponseHelper::sendJSONResponse($hospitalities, 200, $response);
		} catch (Exception $e) {
			return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], 500);
		}
	}
}
