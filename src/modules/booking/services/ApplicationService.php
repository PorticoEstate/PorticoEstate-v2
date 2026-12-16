<?php

namespace App\modules\booking\services;

use App\modules\booking\helpers\ApplicationHold;
use App\modules\booking\models\Allocation;
use App\modules\booking\repositories\ApplicationCommentElementRepository;
use App\modules\booking\repositories\ApplicationRepository;
use App\modules\booking\services\EmailService;
use RuntimeException;
use Sanitizer;

/**
 * Business logic for application case-officer workflows.
 *
 * Handles assign / unassign / dashboard-toggle including
 * propagation to combined (related) applications when the
 * `combined_applications_mode` config is enabled.
 */
class ApplicationService
{
	private ApplicationRepository $repo;
	private bool $combineApplications;
	private bool $enableHospitality;

	public function __construct(ApplicationRepository $repo)
	{
		$this->repo = $repo;

		$config = $this->repo->fetchBookingConfig();
		$this->combineApplications = !empty($config['combined_applications_mode']);
		$this->enableHospitality = !empty($config['enable_hospitality']);
	}

	// ── Assign ──────────────────────────────────────────────────────────

	/**
	 * Assign the current user as case officer on an application
	 * (and on every related combined application when enabled).
	 *
	 * @throws RuntimeException if the application does not exist.
	 */
	public function assignCurrentUser(int $appId, int $accountId): void
	{
		$row = $this->repo->getById($appId);
		if (!$row)
		{
			throw new RuntimeException('Application not found', 404);
		}

		$authorName = $this->repo->fetchAccountName($accountId) ?? 'Unknown';
		$commentText = "User '{$authorName}' was assigned";

		// Assign + status transition on the primary application
		$this->repo->assignCaseOfficer($appId, $accountId);
		if (($row['status'] ?? '') === 'NEW')
		{
			$this->repo->updateStatus($appId, 'PENDING');
		}
		$this->repo->addComment($appId, $authorName, $commentText, 'ownership');

		// Propagate to related applications when combining is enabled
		if ($this->combineApplications)
		{
			$relatedInfo = $this->repo->getRelatedApplications($appId);
			if ($relatedInfo['total_count'] > 1)
			{
				$relatedIds = array_filter(
					$relatedInfo['application_ids'],
					fn(int $id) => $id !== $appId
				);

				$relatedRows = $this->repo->getByIds($relatedIds);

				foreach ($relatedIds as $relatedId)
				{
					$relatedRow = $relatedRows[$relatedId] ?? null;
					if (!$relatedRow)
					{
						continue;
					}

					// Only assign if not already assigned to this user
					if (($relatedRow['case_officer_id'] ?? null) == $accountId)
					{
						continue;
					}

					$this->repo->assignCaseOfficer($relatedId, $accountId);

					if (($relatedRow['status'] ?? '') === 'NEW')
					{
						$this->repo->updateStatus($relatedId, 'PENDING');
					}

					$this->repo->addComment($relatedId, $authorName, $commentText, 'ownership');
				}
			}
		}
	}

	// ── Unassign ────────────────────────────────────────────────────────

	/**
	 * Unassign the current user from an application
	 * (and from every related combined application where they are CO).
	 *
	 * @throws RuntimeException if the application does not exist or the user is not CO.
	 */
	public function unassignCurrentUser(int $appId, int $accountId): void
	{
		$row = $this->repo->getById($appId);
		if (!$row)
		{
			throw new RuntimeException('Application not found', 404);
		}

		if ((int) ($row['case_officer_id'] ?? 0) !== $accountId)
		{
			throw new RuntimeException('You are not the case officer', 403);
		}

		$authorName = $this->repo->fetchAccountName($accountId) ?? 'Unknown';
		$commentText = "User '{$authorName}' was unassigned";

		// Unassign primary
		$this->repo->unassignCaseOfficer($appId);
		$this->repo->addComment($appId, $authorName, $commentText, 'ownership');

		// Reset dashboard visibility (legacy behavior)
		$this->repo->updateDisplayInDashboard($appId, 1);

		// Propagate to related applications when combining is enabled
		if ($this->combineApplications)
		{
			$relatedInfo = $this->repo->getRelatedApplications($appId);
			if ($relatedInfo['total_count'] > 1)
			{
				$relatedIds = array_filter(
					$relatedInfo['application_ids'],
					fn(int $id) => $id !== $appId
				);

				$relatedRows = $this->repo->getByIds($relatedIds);

				foreach ($relatedIds as $relatedId)
				{
					$relatedRow = $relatedRows[$relatedId] ?? null;
					if (!$relatedRow)
					{
						continue;
					}

					// Only unassign if this user IS the case officer on that related app
					if ((int) ($relatedRow['case_officer_id'] ?? 0) !== $accountId)
					{
						continue;
					}

					$this->repo->unassignCaseOfficer($relatedId);
					$this->repo->addComment($relatedId, $authorName, $commentText, 'ownership');
				}
			}
		}
	}

	// ── Toggle dashboard ────────────────────────────────────────────────

	/**
	 * Toggle the display_in_dashboard flag for an application.
	 * Only the assigned case officer may toggle.
	 *
	 * @return int The new display_in_dashboard value (0 or 1).
	 * @throws RuntimeException if the application does not exist or the user is not CO.
	 */
	public function toggleDashboard(int $appId, int $accountId): int
	{
		$row = $this->repo->getById($appId);
		if (!$row)
		{
			throw new RuntimeException('Application not found', 404);
		}

		if ((int) ($row['case_officer_id'] ?? 0) !== $accountId)
		{
			throw new RuntimeException('You are not the case officer', 403);
		}

		$current = (int) ($row['display_in_dashboard'] ?? 1);
		$newValue = $current === 1 ? 0 : 1;
		$this->repo->updateDisplayInDashboard($appId, $newValue);

		return $newValue;
	}

	// ── Add comment (reply to applicant) ───────────────────────────────

	/**
	 * Add a comment to the application and send email notification.
	 *
	 * $elementType/$elementId make it a reply on one element (allocation, event or
	 * booking) of THIS application; anything else is refused with a 400.
	 */
	public function addComment(int $appId, int $accountId, string $comment, ?string $elementType = null, ?int $elementId = null): void
	{
		$row = $this->repo->getById($appId);
		if (!$row)
		{
			throw new RuntimeException('Application not found', 404);
		}

		if ($elementType !== null || $elementId !== null)
		{
			if (
				$elementType === null || $elementId === null
				|| !(new ApplicationCommentElementRepository())->belongsToApplication($appId, $elementType, $elementId)
			)
			{
				throw new RuntimeException('The element does not belong to this application', 400);
			}
		}

		// Sanitise the rich-editor HTML ONCE here, on write. The stored value is then
		// trusted HTML for every consumer: the two legacy decoders (admin history,
		// bookingfrontend/inc/class.uiapplication.inc.php) keep working unchanged since
		// they still get valid HTML, while the mail template and the Next client can
		// render it unescaped instead of dumping literal tags.
		$comment = Sanitizer::clean_html($comment);

		$authorName = $this->repo->fetchAccountName($accountId) ?? 'Unknown';
		$commentId = $this->repo->addComment($appId, $authorName, $comment, 'comment', $elementType, $elementId);

		// Send email notification (non-fatal on failure). Pass the officer's reply text
		// so the applicant email contains the actual message — without it the email is
		// rebuilt from the DB row alone and the reply body is empty.
		$this->sendNotificationSafe($appId, $comment);

		// Broadcast the live thread-update event regardless of whether there is a
		// resolvable applicant to notify, and create the in-app notification (bell)
		// only when customer_ssn resolves to someone. Non-fatal on failure.
		try
		{
			$customerSsn = $row['customer_ssn'] ?? '';
			$notificationService = new NotificationService();

			if (empty($customerSsn))
			{
				$notificationService->broadcastCommentEvent($appId, $commentId, $authorName, $comment);
			}
			else
			{
				$notificationService->createCommentNotification(
					$appId,
					$commentId,
					$authorName,
					$comment,
					'bb_user',
					$customerSsn
				);
			}
		}
		catch (\Throwable $e)
		{
			error_log("Failed to create applicant notification for application {$appId}: " . $e->getMessage());
		}
	}

	// ── Add internal note ──────────────────────────────────────────────

	/**
	 * Add an internal (admin-only) note to the application.
	 */
	public function addInternalNote(int $appId, int $accountId, string $content): void
	{
		$row = $this->repo->getById($appId);
		if (!$row)
		{
			throw new RuntimeException('Application not found', 404);
		}

		$this->repo->addInternalNote($appId, $accountId, $content);
	}

	// ── Accept application ─────────────────────────────────────────────

	/**
	 * Accept an application: status change, activate associations, handle combined apps.
	 *
	 * @return array{status: string, accepted_ids: int[], rejected_ids: int[]}
	 */
	public function acceptApplication(int $appId, int $accountId, string $message, bool $sendEmail): array
	{
		$row = $this->repo->getById($appId);
		if (!$row)
		{
			throw new RuntimeException('Application not found', 404);
		}

		$status = $row['status'] ?? '';
		if (!in_array($status, ['PENDING', 'REJECTED', 'NEWPARTIAL1']))
		{
			throw new RuntimeException('Application cannot be accepted in current status: ' . $status, 400);
		}

		$numAssoc = $this->repo->countAssociations($appId);
		if ($numAssoc === 0)
		{
			throw new RuntimeException(lang('booking.One or more bookings, allocations or events needs to be created before an application can be Accepted'), 400);
		}

		// Second reason the same gate can refuse: every hospitality order must
		// have been decided first. Counted over the whole combined group, using
		// the same ids as ApplicationController's toolbar — the orders tab lists
		// the group, so a gate scoped to this row alone would refuse and permit
		// in different places than the interface says it will.
		//
		// Gated on enable_hospitality for the same reason the toolbar is: with
		// hospitality switched off there is no orders tab, so a leftover pending
		// row would block Accept with no interface anywhere to clear it.
		if ($this->enableHospitality)
		{
			$groupIds = $this->repo->getRelatedApplications($appId)['application_ids'];

			try
			{
				$numPending = $this->repo->countPendingHospitalityOrders($groupIds);
			}
			catch (\Throwable $e)
			{
				// The count could not be computed. A gate must not fail open on an
				// error it cannot interpret: an unknown count blocks the accept
				// rather than permitting it. The underlying message is deliberately
				// not returned to the client.
				throw new RuntimeException(
					'Cannot accept: unable to verify whether hospitality orders are still awaiting a decision',
					503
				);
			}

			if ($numPending > 0)
			{
				throw new RuntimeException(
					'Cannot accept: ' . $numPending . ' hospitality order(s) still awaiting a decision',
					400
				);
			}
		}

		$authorName = $this->repo->fetchAccountName($accountId) ?? 'Unknown';

		// Add optional message as comment
		if (!empty($message))
		{
			$this->repo->addComment($appId, $authorName, $message, 'comment');
		}

		// Accept primary application
		$this->repo->updateStatus($appId, 'ACCEPTED');
		$this->repo->activateAssociations($appId);

		$acceptedIds = [$appId];
		$rejectedIds = [];
		// Every application in the combined cart, set only when there is one
		$cartIds = [];

		// Handle combined applications
		if ($this->combineApplications)
		{
			$relatedInfo = $this->repo->getRelatedApplications($appId);
			if ($relatedInfo['total_count'] > 1)
			{
				$cartIds = $this->cartIdsParentFirst($relatedInfo);
				$relatedIds = array_filter(
					$relatedInfo['application_ids'],
					fn(int $id) => $id !== $appId
				);

				foreach ($relatedIds as $relatedId)
				{
					$relatedAssocCount = $this->repo->countAssociations($relatedId);
					if ($relatedAssocCount > 0)
					{
						// Accept related apps that have associations
						$this->repo->updateStatus($relatedId, 'ACCEPTED');
						$this->repo->activateAssociations($relatedId);
						$acceptedIds[] = $relatedId;
					}
					else
					{
						// Auto-reject related apps without associations
						$this->repo->updateStatus($relatedId, 'REJECTED');
						$this->repo->addComment(
							$relatedId,
							$authorName,
							'Automatisk avslått: Ingen tildelinger ble opprettet for denne søknaden.',
							'comment'
						);
						$rejectedIds[] = $relatedId;
					}
				}
			}
		}

		// One email to the applicant: for a combined cart it covers every part and its
		// outcome (an auto-rejected part is listed there, not mailed separately).
		if ($sendEmail)
		{
			$this->sendStatusNotification($appId, $cartIds, $message);
		}

		return [
			'status'       => 'ok',
			'accepted_ids' => $acceptedIds,
			'rejected_ids' => $rejectedIds,
		];
	}

	// ── Reject application ─────────────────────────────────────────────

	/**
	 * Reject an application: status change, deactivate associations, handle combined apps.
	 *
	 * @param bool $cascade When true (default) the rejection propagates to every related
	 *                      application in a combined cart. When false only $appId is
	 *                      rejected — used by the per-application "Avslå" so a case
	 *                      officer can reject one sub-application while keeping its
	 *                      siblings open.
	 */
	public function rejectApplication(int $appId, int $accountId, string $reason, bool $sendEmail, bool $cascade = true): void
	{
		$row = $this->repo->getById($appId);
		if (!$row)
		{
			throw new RuntimeException('Application not found', 404);
		}

		$authorName = $this->repo->fetchAccountName($accountId) ?? 'Unknown';

		// Add rejection reason as comment
		if (!empty($reason))
		{
			$this->repo->addComment($appId, $authorName, $reason, 'comment');
		}

		// Reject primary application
		$this->repo->updateStatus($appId, 'REJECTED');
		$this->repo->deactivateAssociations($appId);

		// Every application in the combined cart, set only when the rejection cascades to one
		$cartIds = [];

		// Handle combined applications (skipped for a single-application rejection)
		if ($cascade && $this->combineApplications)
		{
			$relatedInfo = $this->repo->getRelatedApplications($appId);
			if ($relatedInfo['total_count'] > 1)
			{
				$cartIds = $this->cartIdsParentFirst($relatedInfo);
				$relatedIds = array_filter(
					$relatedInfo['application_ids'],
					fn(int $id) => $id !== $appId
				);

				foreach ($relatedIds as $relatedId)
				{
					$this->repo->updateStatus($relatedId, 'REJECTED');
					$this->repo->deactivateAssociations($relatedId);
					$this->repo->addComment($relatedId, $authorName, $reason, 'comment');
				}
			}
		}

		// One email to the applicant, covering the whole cart when the rejection cascaded
		if ($sendEmail)
		{
			$this->sendStatusNotification($appId, $cartIds, $reason);
		}
	}

	// ── Reassign case officer ──────────────────────────────────────────

	/**
	 * Reassign an application to a different case officer.
	 * Propagates to combined apps when enabled.
	 */
	public function reassignCaseOfficer(int $appId, int $accountId, int $newUserId): void
	{
		$row = $this->repo->getById($appId);
		if (!$row)
		{
			throw new RuntimeException('Application not found', 404);
		}

		$newUserName = $this->repo->fetchAccountName($newUserId) ?? 'Unknown';
		$commentText = "User '{$newUserName}' was assigned";

		// Assign + status transition on the primary application
		$this->repo->assignCaseOfficer($appId, $newUserId);
		if (($row['status'] ?? '') === 'NEW')
		{
			$this->repo->updateStatus($appId, 'PENDING');
		}
		$this->repo->addComment($appId, $newUserName, $commentText, 'ownership');

		// Propagate to related applications when combining is enabled
		if ($this->combineApplications)
		{
			$relatedInfo = $this->repo->getRelatedApplications($appId);
			if ($relatedInfo['total_count'] > 1)
			{
				$relatedIds = array_filter(
					$relatedInfo['application_ids'],
					fn(int $id) => $id !== $appId
				);

				$relatedRows = $this->repo->getByIds($relatedIds);

				foreach ($relatedIds as $relatedId)
				{
					$relatedRow = $relatedRows[$relatedId] ?? null;
					if (!$relatedRow) continue;

					if (($relatedRow['case_officer_id'] ?? null) == $newUserId) continue;

					$this->repo->assignCaseOfficer($relatedId, $newUserId);
					if (($relatedRow['status'] ?? '') === 'NEW')
					{
						$this->repo->updateStatus($relatedId, 'PENDING');
					}
					$this->repo->addComment($relatedId, $newUserName, $commentText, 'ownership');
				}
			}
		}
	}

	// ── Messenger ──────────────────────────────────────────────────────

	/**
	 * Send a message to the application's case officer via the internal messenger.
	 */
	public function sendMessage(int $appId, int $fromAccountId, string $subject, string $content): void
	{
		$app = $this->repo->getById($appId);
		if (!$app)
		{
			throw new RuntimeException('Application not found', 404);
		}

		$caseOfficerId = (int) ($app['case_officer_id'] ?? 0);
		if (!$caseOfficerId)
		{
			throw new RuntimeException('No case officer assigned', 400);
		}
		if ($caseOfficerId === $fromAccountId)
		{
			throw new RuntimeException('Cannot send message to yourself', 400);
		}

		$messenger = \CreateObject('messenger.somessenger');
		$messenger->send_message([
			'to'      => $caseOfficerId,
			'subject' => $subject,
			'content' => $content,
		]);
	}

	// ── Email helper ───────────────────────────────────────────────────

	/**
	 * Build the application data array needed by EmailService.
	 */
	private function buildEmailApplicationData(int $appId, array $row): array
	{
		$emailApp = $row;
		$emailApp['resources'] = $this->repo->fetchResourceIds($appId);
		$dates = $this->repo->fetchDates($appId);
		$emailApp['dates'] = array_map(function ($d)
		{
			return ['from_' => $d['from_'], 'to_' => $d['to_']];
		}, $dates);
		return $emailApp;
	}

	/**
	 * Turn the case officer's accept/reject message into HTML for the status email.
	 *
	 * The message is plain text from a textarea and is stored as typed, while the email
	 * templates output the comment unescaped. So escape it (markup the officer typed is
	 * shown as text), keep its line breaks, and purify the result like the rich-editor
	 * input from the legacy UI.
	 */
	private function statusMessageToMailHtml(string $message): string
	{
		if ($message === '')
		{
			return '';
		}

		return Sanitizer::clean_html(nl2br(htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false));
	}

	/**
	 * The ids of a combined cart with the parent first, then the other parts by id. This is
	 * the order the legacy group email gets them in (soapplication::get_related_applications):
	 * the email takes its "Se søknad" number from the first one and, when the parent is
	 * accepted, its link from the parent, so the two only agree when the parent comes first.
	 *
	 * @param array{application_ids: int[], parent_id: ?int} $relatedInfo
	 * @return int[]
	 */
	private function cartIdsParentFirst(array $relatedInfo): array
	{
		$parentId = (int) ($relatedInfo['parent_id'] ?? 0);
		$parentFirst = $parentId > 0 ? [$parentId] : [];

		return array_values(array_unique(array_merge($parentFirst, $relatedInfo['application_ids'])));
	}

	/**
	 * Send the accept/reject email to the applicant, carrying the case officer's message.
	 *
	 * @param int[]  $cartIds Every application in the combined cart, or empty for a single
	 *                        application. A cart gets one email listing each part and its
	 *                        outcome, as the legacy UI sends it.
	 * @param string $message The case officer's message as typed ('' for none).
	 */
	private function sendStatusNotification(int $appId, array $cartIds, string $message): void
	{
		$messageHtml = $this->statusMessageToMailHtml($message);

		if (!empty($cartIds))
		{
			$this->sendGroupNotificationSafe($cartIds, $messageHtml);
		}
		else
		{
			$this->sendNotificationSafe($appId, null, $messageHtml);
		}
	}

	/**
	 * Send one notification email covering every application in a combined cart,
	 * suppressing exceptions (logs on failure).
	 *
	 * @param int[]  $appIds            The cart's applications, in the order the legacy
	 *                                  group email gets them (parent first).
	 * @param string $statusMessageHtml The case officer's message, already made safe by
	 *                                  statusMessageToMailHtml() ('' for none).
	 */
	private function sendGroupNotificationSafe(array $appIds, string $statusMessageHtml): void
	{
		try
		{
			$applications = [];
			foreach ($appIds as $id)
			{
				$row = $this->repo->getById($id);
				if (!$row) continue;

				$emailApp = $this->buildEmailApplicationData($id, $row);
				if ($statusMessageHtml !== '')
				{
					$emailApp['comment'] = $statusMessageHtml;
				}
				$applications[] = $emailApp;
			}

			if (empty($applications)) return;

			$emailService = new EmailService();
			$emailService->sendApplicationGroupNotification($applications, false);
		}
		catch (\Throwable $e)
		{
			error_log('Failed to send group notification for applications ' . implode(',', $appIds) . ': ' . $e->getMessage());
		}
	}

	/**
	 * Send notification email, suppressing exceptions (logs on failure).
	 *
	 * @param string|null $commentText       When set (case-officer reply path), the text is
	 *                                       threaded into the email body so the applicant sees
	 *                                       the actual message, and the comment email is sent
	 *                                       regardless of status.
	 * @param string      $statusMessageHtml The case officer's accept/reject message, already
	 *                                       made safe by statusMessageToMailHtml(). Shown in
	 *                                       the status email; '' leaves that section out.
	 */
	private function sendNotificationSafe(int $appId, ?string $commentText = null, string $statusMessageHtml = ''): void
	{
		try
		{
			$row = $this->repo->getById($appId);
			if (!$row) return;

			$emailApp = $this->buildEmailApplicationData($appId, $row);
			// A non-null comment text means this is an explicit case-officer reply: render
			// the comment email (regardless of status) and carry the message text.
			$isCommentReply = $commentText !== null;
			if ($isCommentReply)
			{
				$emailApp['comment'] = $commentText;
			}
			elseif ($statusMessageHtml !== '')
			{
				$emailApp['comment'] = $statusMessageHtml;
			}
			$emailService = new EmailService();
			$emailService->sendApplicationNotification($emailApp, false, false, $isCommentReply);
		}
		catch (\Throwable $e)
		{
			error_log("Failed to send notification for application {$appId}: " . $e->getMessage());
		}
	}

	// ── Recurring preview ──────────────────────────────────────────────

	/**
	 * Generate a preview of recurring allocation dates for an application.
	 *
	 * Reimplements legacy generate_recurring_preview() logic cleanly:
	 * - Parses recurring_info JSON (field_interval, outseason, repeat_until)
	 * - Generates dates at N-week intervals from the first application date
	 * - Checks each date against existing allocations and collisions
	 *
	 * @throws RuntimeException if the application is not found or has no recurring data.
	 */
	public function generateRecurringPreview(int $appId): array
	{
		$app = $this->repo->getById($appId);
		if (!$app)
		{
			throw new RuntimeException('Application not found', 404);
		}

		$rawRecurring = $app['recurring_info'] ?? null;
		$recurringData = null;
		if (!empty($rawRecurring) && is_string($rawRecurring))
		{
			$recurringData = json_decode($rawRecurring, true);
		}
		elseif (is_array($rawRecurring))
		{
			$recurringData = $rawRecurring;
		}

		if (!is_array($recurringData))
		{
			throw new RuntimeException('Application has no recurring data', 400);
		}

		// Fetch first application date
		$dates = $this->repo->fetchDates($appId);
		if (empty($dates))
		{
			throw new RuntimeException('Application has no dates', 400);
		}

		$firstDate = $dates[0];
		$fromTs = strtotime($firstDate['from_']);
		$toTs = strtotime($firstDate['to_']);

		if (!$fromTs || !$toTs)
		{
			throw new RuntimeException('Invalid date format', 400);
		}

		// Interval in weeks (default 1)
		$intervalWeeks = max(1, (int) ($recurringData['field_interval'] ?? 1));
		$intervalSeconds = $intervalWeeks * 7 * 86400;

		// Determine end date
		$repeatUntilTs = null;
		$seasonInfo = null;
		// Whether the resolved bound is an INCLUSIVE end DATE that has to be
		// advanced by one whole day - see the comment above the bump below. Every
		// branch that assigns $repeatUntilTs sets this explicitly.
		$boundIsInclusive = false;
		$buildingId = (int) ($app['building_id'] ?? 0);

		if ($buildingId > 0)
		{
			$season = $this->repo->fetchSeasonInfo($buildingId, $firstDate['from_']);
			if ($season)
			{
				$seasonInfo = [
					'id'   => (int) $season['id'],
					'name' => $season['name'],
					'from_' => $season['from_'],
					'to_'   => $season['to_'],
				];

				if (!empty($recurringData['outseason']))
				{
					// Use season end date - inclusive (legacy :789)
					$repeatUntilTs = strtotime($season['to_']);
					$boundIsInclusive = true;
				}
			}
		}

		if ($repeatUntilTs === null && !empty($recurringData['repeat_until']))
		{
			// The date the citizen picked - inclusive (legacy :783)
			$repeatUntilTs = strtotime($recurringData['repeat_until']);
			$boundIsInclusive = true;
		}

		// Fallback: season end or +3 months from first date (matches legacy DateInterval P3M)
		if (!$repeatUntilTs)
		{
			if ($seasonInfo)
			{
				// Season end - inclusive (legacy :789), same as the outseason path
				$repeatUntilTs = strtotime($seasonInfo['to_']);
				$boundIsInclusive = true;
			}
			else
			{
				// NOT inclusive and NOT bumped - see the comment below
				$repeatUntilTs = strtotime('+3 months', $fromTs);
				$boundIsInclusive = false;
			}
		}

		// An INCLUSIVE end DATE has to be advanced by one whole day. A citizen who
		// picks 24.09 means "and including 24.09", but a bare date parses to
		// midnight at the START of that day, and the loop below compares each
		// occurrence's END datetime against this bound - so an occurrence on the
		// boundary date (13:00-14:00, say) is strictly greater than its own day's
		// midnight and gets dropped, at every interval. The legacy allocation
		// wizard advances the bound for exactly this reason, and this bump covers
		// precisely the branches legacy does:
		//   - the date the citizen picked  (class.uiallocation.inc.php:783)
		//   - the season end, both paths   (class.uiallocation.inc.php:789)
		// both `+ 60 * 60 * 24`, which is why legacy lists 5 occurrences where this
		// path listed 4 on identical input.
		//
		// The `+3 months` fallback is DELIBERATELY EXCLUDED. It is not a date
		// anyone picked and it has no legacy analogue: class.uiapplication.inc.php
		// :4914-4915 is `clone $from_time; ->add(new DateInterval('P3M'))` with no
		// +1 day, and the allocation wizard has no such branch at all. The premise
		// above does not hold there either - strtotime('+3 months', $fromTs) carries
		// the start TIME (13:00), not midnight, so there is nothing to advance past.
		// Bumping it grew the series by an occurrence legacy never produced (14
		// where legacy gives 13, on a weekly series from 2026-04-02 13:00).
		//
		// Raw seconds rather than day-aware arithmetic on purpose: legacy expands
		// the whole series in raw seconds ($interval = weeks * 60*60*24*7), so only
		// raw seconds reproduces it across a DST transition too.
		if ($boundIsInclusive)
		{
			$repeatUntilTs += 86400;
		}

		// Fetch resources
		$resourceIds = $this->repo->fetchResourceIds($appId);
		$resourceNames = $this->repo->getResourceNames($resourceIds);
		$resourceDisplay = implode(', ', $resourceNames);

		// Generate the occurrences
		$occurrences = [];
		$maxIterations = 50;
		$i = 0;

		// Loop: from_ts + (interval * i) until repeat_until, matching legacy condition
		while (($toTs + ($intervalSeconds * $i)) <= $repeatUntilTs && $i < $maxIterations)
		{
			$occurrences[] = [
				'from_' => date('Y-m-d H:i', $fromTs + ($intervalSeconds * $i)),
				'to_'   => date('Y-m-d H:i', $toTs + ($intervalSeconds * $i)),
			];
			$i++;
		}

		// Every element linked to this application, of any type and active or
		// not, placed on the occurrence it belongs to - also after its time was
		// changed (placeElements). An occurrence holding an active element of
		// its own exists: createRecurringAllocations skips it, so a moved
		// occurrence is never created a second time. Only the series' own
		// allocations are placed by date alone - see placeElements.
		$placement = $this->placeElements(
			$occurrences,
			$this->repo->fetchAssociations($appId),
			$this->repo->fetchAllocationGroupMap($appId),
			true
		);

		$items = [];
		$counts = ['total' => 0, 'existing' => 0, 'conflict' => 0, 'inactive' => 0, 'creatable' => 0];

		foreach ($occurrences as $index => $occurrence)
		{
			$itemFrom = $occurrence['from_'];
			$itemTo = $occurrence['to_'];
			$itemFromTs = strtotime($itemFrom);
			$itemToTs = strtotime($itemTo);
			$elements = $placement['placed'][$index] ?? [];

			$item = [
				'from_'            => $itemFrom,
				'to_'              => $itemTo,
				'date_display'     => date('d.m.Y', $itemFromTs),
				'day_name'         => $this->norwegianDayName($itemFromTs),
				'time_display'     => date('H:i', $itemFromTs) . ' - ' . date('H:i', $itemToTs),
				'resource_display' => $resourceDisplay,
				'exists'           => false,
				'inactive_only'    => false,
				'allocation_id'    => null,
				'has_conflict'     => false,
				'conflict_details' => [],
				'schedule_link'    => '/?menuaction=bookingfrontend.uibuilding.schedule&id='
					. $buildingId . '&backend=1&date=' . date('Y-m-d', $itemFromTs),
				'associations'     => $elements,
			];

			// Check if the occurrence already holds an active element of its own
			foreach ($elements as $element)
			{
				if ((int) $element['active'] !== 1)
				{
					continue;
				}
				$item['exists'] = true;
				if ($element['type'] === 'allocation' && $item['allocation_id'] === null)
				{
					$item['allocation_id'] = (int) $element['id'];
				}
			}

			// Collisions with anything that is not the occurrence's own. For an
			// open occurrence this is the same set as conflict_details below.
			$item['collision_foreign_details'] = $this->slotForeignCollisions(
				$resourceIds,
				$itemFrom,
				$itemTo,
				$elements
			);
			$item['collision_foreign'] = !empty($item['collision_foreign_details']);

			if ($item['exists'])
			{
				$counts['existing']++;
			}
			else
			{
				// Check collision. Own elements included on purpose: this is what
				// stops createRecurringAllocations from booking over them.
				if ($this->repo->hasCollision($resourceIds, $itemFrom, $itemTo))
				{
					$item['has_conflict'] = true;
					$item['conflict_details'] = $this->repo->getCollisionDetails(
						$resourceIds,
						$itemFrom,
						$itemTo
					);
					$counts['conflict']++;
				}
				elseif (!empty($elements))
				{
					// Elements of its own, and none active (an active one is `exists`).
					// Not creatable: accept reactivates every element of the
					// application, so a new allocation would sit active beside the old
					// one on the same slot. `exists` stays active-only on purpose - the
					// applicant's Min side reads it (bookingfrontend RecurringSeriesService).
					$item['inactive_only'] = true;
					$counts['inactive']++;
				}
				else
				{
					$counts['creatable']++;
				}
			}

			$counts['total']++;
			$items[] = $item;
		}

		// Linked elements that belong to no occurrence - moved to another day, or
		// created outside the series. Kept in their own key and never appended to
		// `items`: createRecurringAllocations creates an allocation for every
		// item that is neither existing nor conflicting.
		$outsideSeries = [];
		foreach ($placement['unplaced'] as $association)
		{
			$assocFromTs = strtotime((string) $association['from_']);
			$assocToTs = strtotime((string) $association['to_']);
			$outsideSeries[] = $association + [
				'date_display' => $assocFromTs ? date('d.m.Y', $assocFromTs) : '',
				'day_name'     => $assocFromTs ? $this->norwegianDayName($assocFromTs) : '',
				'time_display' => $assocFromTs && $assocToTs
					? date('H:i', $assocFromTs) . ' - ' . date('H:i', $assocToTs) : '',
			];
		}
		usort($outsideSeries, fn($a, $b) => strcmp((string) $a['from_'], (string) $b['from_']));

		return [
			'items'          => $items,
			'outside_series' => $outsideSeries,
			'counts'         => $counts,
			'can_create'     => $counts['creatable'] > 0,
			'season_info'    => $seasonInfo,
			'recurring_data' => $recurringData,
			'interval_weeks' => $intervalWeeks,
		];
	}

	// ── Applications holding a date row's time ─────────────────────────

	/**
	 * What applications hold a date row's requested time on its resources, for the case officer: the same rule the
	 * citizen's timeslot submit refuses on (ApplicationHold). Display only; it decides nothing.
	 *
	 *  - holds_slot: the row's own application holds the time against citizens' timeslot bookings: it is active,
	 *    neither rejected nor cancelled, and one of its resources takes timeslot bookings. A citizen picking the time
	 *    is then told the resource is already reserved, also while the row still reads «Ledig».
	 *  - competing_applications: every other submitted application holding an overlapping time, with its applicant,
	 *    status and time, one entry per application and date. Officers see applicants already; the show endpoint and
	 *    the application list check no access per application or building (booking `run` only), so every entry is
	 *    one the officer can open.
	 *  - cart_holds: the times other sessions have picked in a cart and not submitted (NEWPARTIAL1). A cart line has
	 *    no applicant yet; booking.soblock::delete_expired removes it 4 hours after it was created.
	 *
	 * @param array $app the row's bb_application row (status, active)
	 * @param array $resources the application's resources (ApplicationRepository::fetchResources)
	 * @return array{holds_slot: bool, competing_applications: array, cart_holds: array}
	 */
	public function slotApplicationHolds(array $app, array $resources, string $from, string $to): array
	{
		$appId = (int) $app['id'];
		$resourceIds = array_map('intval', array_column($resources, 'id'));

		$takesTimeslots = false;
		foreach ($resources as $resource)
		{
			if ((int) ($resource['simple_booking'] ?? 0) === 1)
			{
				$takesTimeslots = true;
			}
		}

		$competing = [];
		$carts = [];
		foreach ($this->repo->fetchApplicationHolds($resourceIds, $from, $to) as $row)
		{
			if ($row['id'] === $appId)
			{
				continue;
			}
			$key = $row['id'] . '|' . $row['from_'] . '|' . $row['to_'];
			if ($row['status'] === ApplicationHold::STATUS_CART)
			{
				$carts[$key] = ['from_' => $row['from_'], 'to_' => $row['to_']];
				continue;
			}
			$isOrganization = $row['customer_identifier_type'] === 'organization_number'
				&& $row['customer_organization_name'] !== '';
			$competing[$key] = [
				'id'        => $row['id'],
				'status'    => $row['status'],
				'applicant' => $isOrganization ? $row['customer_organization_name'] : $row['contact_name'],
				'from_'     => $row['from_'],
				'to_'       => $row['to_'],
			];
		}

		return [
			'holds_slot'             => $takesTimeslots && ApplicationHold::isHolding((string) $app['status'], $app['active']),
			'competing_applications' => array_values($competing),
			'cart_holds'             => array_values($carts),
		];
	}

	// ── Element placement ──────────────────────────────────────────────

	/**
	 * The application's date rows, keyed by date id: the elements placed on each
	 * row (placeElements) and what the row collides with that is not its own
	 * (slotForeignCollisions).
	 *
	 * @param array $dates bb_application_date rows of the application
	 * @param int[] $resourceIds the application's resources
	 * @return array<int, array{associations: array, collision_foreign_details: array}>
	 */
	public function placeDateElements(int $appId, array $dates, array $resourceIds): array
	{
		$slots = [];
		foreach ($dates as $date)
		{
			$slots[(int) $date['id']] = $date;
		}

		$placement = $this->placeElements(
			$slots,
			$this->repo->fetchAssociations($appId),
			$this->repo->fetchAllocationGroupMap($appId)
		);

		$rows = [];
		foreach ($slots as $dateId => $date)
		{
			$elements = $placement['placed'][$dateId] ?? [];
			$rows[$dateId] = [
				'associations'              => $elements,
				'collision_foreign_details' => $this->slotForeignCollisions(
					$resourceIds,
					$date['from_'],
					$date['to_'],
					$elements
				),
			];
		}
		return $rows;
	}

	/**
	 * Place an application's linked elements on its slots - its date rows, or
	 * the occurrences of a recurring application.
	 *
	 * Nothing stored links an element to the slot it was created from: elements
	 * carry only application_id, and date rows are deleted and re-inserted when
	 * an application is edited. So the link is recovered from the times:
	 *  1. an element starting exactly when a slot starts belongs to it - any
	 *     number of them;
	 *  2. any other element goes to a slot on the same calendar date, or one it
	 *     overlaps, that holds no element of its type yet: the largest overlap,
	 *     then the nearest start, then the first slot. Allocations of the
	 *     series' recurrence group are placed first, so a moved occurrence wins
	 *     its date over an extra allocation made on the same day. The series is
	 *     the oldest group, the one resolveAllocationGroupId reuses.
	 *     With $dateMatchSeriesOnly - a recurring application's occurrences -
	 *     only the series' allocations are matched by date alone; any other
	 *     element has to overlap the occurrence. An occurrence holding an
	 *     element exists, so an unrelated element made on its date would
	 *     otherwise stop the series from ever being created on that day;
	 *  3. what is left belongs to no slot. An element moved to another day ends
	 *     up here: nothing is left to tell which slot it came from.
	 *
	 * @param array<int|string, array{from_:string, to_:string}> $slots
	 * @param array $elements bb_application_association rows of ONE application
	 * @param array<int, ?int> $allocationGroups allocation id => allocation_group_id
	 * @return array{placed: array<int|string, array>, unplaced: array}
	 */
	private function placeElements(array $slots, array $elements, array $allocationGroups, bool $dateMatchSeriesOnly = false): array
	{
		$slotTimes = [];
		foreach ($slots as $key => $slot)
		{
			$from = strtotime((string) $slot['from_']);
			$to = strtotime((string) $slot['to_']);
			if ($from && $to)
			{
				$slotTimes[$key] = ['from' => $from, 'to' => $to, 'date' => date('Y-m-d', $from)];
			}
		}

		$placed = [];
		$typesPlaced = [];
		$place = function ($key, array $element) use (&$placed, &$typesPlaced)
		{
			$placed[$key][] = $element;
			$typesPlaced[$key][$element['type']] = true;
		};

		// 1. Exact start
		$rest = [];
		foreach ($elements as $element)
		{
			$from = empty($element['from_']) ? false : strtotime((string) $element['from_']);
			$match = null;
			if ($from)
			{
				foreach ($slotTimes as $key => $slot)
				{
					if ($slot['from'] === $from)
					{
						$match = $key;
						break;
					}
				}
			}
			if ($match !== null)
			{
				$place($match, $element);
			}
			else
			{
				$rest[] = $element;
			}
		}

		// 2. Same date or overlap, one element of a type per slot
		$groups = array_filter($allocationGroups, fn($group) => $group !== null);
		$seriesGroup = $groups ? min($groups) : null;
		$inSeries = fn(array $element) => $seriesGroup !== null
			&& $element['type'] === 'allocation'
			&& ($allocationGroups[(int) $element['id']] ?? null) === $seriesGroup;
		usort($rest, fn($a, $b) => [!$inSeries($a), strtotime((string) $a['from_']), (int) $a['id']]
			<=> [!$inSeries($b), strtotime((string) $b['from_']), (int) $b['id']]);

		$unplaced = [];
		foreach ($rest as $element)
		{
			$from = empty($element['from_']) ? false : strtotime((string) $element['from_']);
			$to = empty($element['to_']) ? false : strtotime((string) $element['to_']);
			$byDate = !$dateMatchSeriesOnly || $inSeries($element);
			$best = null;
			if ($from && $to)
			{
				foreach ($slotTimes as $key => $slot)
				{
					if (isset($typesPlaced[$key][$element['type']]))
					{
						continue;
					}
					$overlap = max(0, min($to, $slot['to']) - max($from, $slot['from']));
					if ($overlap === 0 && (!$byDate || date('Y-m-d', $from) !== $slot['date']))
					{
						continue;
					}
					$distance = abs($slot['from'] - $from);
					if (
						$best === null || $overlap > $best['overlap']
						|| ($overlap === $best['overlap'] && $distance < $best['distance'])
					)
					{
						$best = ['key' => $key, 'overlap' => $overlap, 'distance' => $distance];
					}
				}
			}
			if ($best !== null)
			{
				$place($best['key'], $element);
			}
			else
			{
				$unplaced[] = $element;
			}
		}

		return ['placed' => $placed, 'unplaced' => $unplaced];
	}

	/**
	 * Active elements colliding with what a slot holds, other than the slot's
	 * own elements: another application's, or this application's sitting on
	 * another slot. A slot holds the times of its active elements - a moved
	 * element holds its new time - or, with none, the time that was asked for.
	 * Searched on the application's resources, like hasCollision.
	 *
	 * @param array $slotElements the elements placed on the slot
	 * @return array<array{id:int, type:string, name:string, from_:string, to_:string, application_id:?int}>
	 */
	private function slotForeignCollisions(array $resourceIds, string $from, string $to, array $slotElements): array
	{
		$windows = [];
		foreach ($slotElements as $element)
		{
			if ((int) $element['active'] === 1 && !empty($element['from_']) && !empty($element['to_']))
			{
				$windows[] = [(string) $element['from_'], (string) $element['to_']];
			}
		}
		if (!$windows)
		{
			$windows[] = [$from, $to];
		}

		$foreign = [];
		foreach ($windows as [$windowFrom, $windowTo])
		{
			foreach ($this->windowForeignCollisions($resourceIds, $windowFrom, $windowTo, $slotElements) as $collision)
			{
				$foreign[$collision['type'] . ':' . $collision['id']] = $collision;
			}
		}
		return array_values($foreign);
	}

	/**
	 * Active elements colliding with one time window on the resources, other
	 * than the given own elements - the check slotForeignCollisions runs per
	 * window. An applicant's requested new time is checked with it before the
	 * case officer's "Godta endring" applies the time (ApplicationChangeRequestService).
	 *
	 * @param array $ownElements elements ({type, id}) that do not count as collisions
	 * @return array<array{id:int, type:string, name:string, from_:string, to_:string, application_id:?int}>
	 */
	public function windowForeignCollisions(array $resourceIds, string $from, string $to, array $ownElements): array
	{
		$own = [];
		foreach ($ownElements as $element)
		{
			$own[$element['type'] . ':' . $element['id']] = true;
		}

		$foreign = [];
		foreach ($this->repo->getCollisionDetails($resourceIds, $from, $to) as $collision)
		{
			$ref = $collision['type'] . ':' . $collision['id'];
			if (!isset($own[$ref]))
			{
				$foreign[$ref] = $collision;
			}
		}
		return array_values($foreign);
	}

	// ── Create recurring allocations ───────────────────────────────────

	/**
	 * Create allocations for non-conflicting recurring dates that hold no element
	 * of their own, active or inactive.
	 *
	 * @throws RuntimeException if the application is not found or not recurring.
	 */
	public function createRecurringAllocations(int $appId, int $accountId): array
	{
		$app = $this->repo->getById($appId);
		if (!$app)
		{
			throw new RuntimeException('Application not found', 404);
		}

		$preview = $this->generateRecurringPreview($appId);
		$buildingId = (int) ($app['building_id'] ?? 0);

		// Resolve organization ID: prefer stored ID, fall back to lookup by org number
		$organizationId = (int) ($app['customer_organization_id'] ?? 0);
		if ($organizationId === 0 && !empty($app['customer_organization_number']))
		{
			$org = $this->repo->fetchOrganizationByNumber($app['customer_organization_number']);
			if ($org)
			{
				$organizationId = (int) $org['id'];
			}
		}

		$seasonId = $preview['season_info']['id'] ?? 0;
		$resourceIds = $this->repo->fetchResourceIds($appId);
		$buildingName = $buildingId > 0
			? $this->repo->fetchBuildingName($buildingId)
			: '';

		if ($organizationId === 0)
		{
			throw new RuntimeException('Cannot create allocations: organization not found', 400);
		}
		if ($seasonId === 0)
		{
			throw new RuntimeException('Cannot create allocations: no active season found', 400);
		}
		if (empty($resourceIds))
		{
			throw new RuntimeException('Cannot create allocations: no resources linked', 400);
		}

		$authorName = $this->repo->fetchAccountName($accountId) ?? 'Unknown';

		$created = [];
		$failed = [];
		$totalAttempted = 0;

		foreach ($preview['items'] as $item)
		{
			if ($item['exists'])
			{
				continue;
			}
			if ($item['has_conflict'])
			{
				$failed[] = [
					'date'   => $item['date_display'],
					'time'   => $item['time_display'],
					'reason' => 'conflict',
				];
				$totalAttempted++;
				continue;
			}
			// Same flag as the preview's counts, so the button and this loop agree:
			// accept reactivates the occurrence's inactive elements, and another
			// allocation here would double the slot.
			if ($item['inactive_only'])
			{
				continue;
			}

			$totalAttempted++;

			try
			{
				$allocation = new Allocation([
					'application_id' => $appId,
					'organization_id' => $organizationId,
					'season_id'      => $seasonId,
					'from_'          => $item['from_'],
					'to_'            => $item['to_'],
					'cost'           => 0,
					'active'         => 1,
					'completed'      => 0,
					'skip_bas'       => 0,
					'building_name'  => $buildingName,
					'resources'      => $resourceIds,
				]);

				if ($allocation->save())
				{
					$created[] = [
						'id'   => $allocation->id,
						'date' => $item['date_display'],
						'time' => $item['time_display'],
					];
					$this->attachPurchaseOrder((int) $allocation->id, $appId, $authorName);
				}
				else
				{
					$failed[] = [
						'date'   => $item['date_display'],
						'time'   => $item['time_display'],
						'reason' => 'save_failed',
					];
				}
			}
			catch (\Throwable $e)
			{
				$failed[] = [
					'date'   => $item['date_display'],
					'time'   => $item['time_display'],
					'reason' => $e->getMessage(),
				];
			}
		}

		if ($created)
		{
			$groupId = $this->resolveAllocationGroupId($appId);
			$this->repo->setAllocationGroupForIds(array_column($created, 'id'), $groupId);
		}

		return [
			'created'         => $created,
			'failed'          => $failed,
			'total_attempted' => $totalAttempted,
		];
	}

	/**
	 * Create one allocation for a date of the application, from the create
	 * modal (POST /booking/applications/{id}/allocations).
	 *
	 * Validates, authorizes and inserts through the legacy boallocation, like the
	 * legacy form (uiallocation::add): the same required fields, overlap checks
	 * and season fit (soallocation::doValidate), the same role check, then
	 * id_string and the application's purchase order.
	 *
	 * @param array $input whitelisted by ApplicationController::createAllocation
	 * @return array {id, type, edit_url}, or {errors: {field: [message]}} when refused
	 */
	public function createAllocationForApplication(int $appId, int $accountId, array $input): array
	{
		$app = $this->requireApplication($appId);
		$buildingId = (int) ($app['building_id'] ?? 0);

		$allocation = [
			'application_id'                 => $appId,
			'organization_id'                => $input['organization_id'] ?: '',
			'season_id'                      => $input['season_id'] ?: '',
			'building_id'                    => $buildingId,
			'building_name'                  => $this->repo->fetchBuildingName($buildingId),
			'from_'                          => $this->legacyTime($input['from_'], 'Y-m-d H:i'),
			'to_'                            => $this->legacyTime($input['to_'], 'Y-m-d H:i'),
			'resources'                      => $input['resource_ids'],
			'cost'                           => $input['cost'],
			'skip_bas'                       => $input['skip_bas'],
			'additional_invoice_information' => $input['additional_invoice_information'],
			'active'                         => '1',
			'completed'                      => '0',
			// A new allocation is never price locked; uiallocation::add seeds it too.
			'price_locked'                   => 0,
		];
		$this->addCostHistory($allocation, (float) $input['cost']);

		$allocationBo = \CreateObject('booking.boallocation');
		$errors = array_merge_recursive(
			$this->checkResources($buildingId, $input['resource_ids']),
			$this->legacyValidate($allocationBo, $allocation)
		);
		if ($errors)
		{
			return ['errors' => $errors];
		}

		if (!$allocationBo->allow_create($allocation))
		{
			throw new RuntimeException('Not allowed to create this allocation', 403);
		}

		$db = \App\Database\Db::getInstance();
		if ($db->get_transaction())
		{
			throw new RuntimeException('Cannot create the booking inside an open transaction', 500);
		}

		$db->transaction_begin();
		try
		{

			$receipt = $allocationBo->add($allocation);
			$allocationId = (int) $receipt['id'];
			$allocationBo->so->update_id_string($allocationId);
			$this->attachPurchaseOrder($allocationId, $appId, $this->currentFullName());
			$db->transaction_commit();
		}
		catch (\Throwable $e)
		{
			$db->transaction_abort();
			error_log("Creating a allocation for application {$appId} failed: " . $e->getMessage());
			throw new RuntimeException('The booking could not be saved', 500);
		}

		return [
			'id'       => $allocationId,
			'type'     => 'allocation',
			'edit_url' => '/?menuaction=booking.uiallocation.show&id=' . $allocationId,
		];
	}

	/**
	 * Create one booking (interntildeling) for a date of the application, from
	 * the create modal (POST /booking/applications/{id}/bookings).
	 *
	 * Like the legacy single-date path (uibooking::add): the booking is validated
	 * through bobooking, and is made inside an allocation for the same
	 * organization, slot and resources, created first. The two inserts share one
	 * transaction, so a failed booking leaves no allocation behind.
	 *
	 * @param array $input whitelisted by ApplicationController::createBooking
	 * @return array {id, type, allocation_id, edit_url}, or {errors: {field: [message]}} when refused
	 */
	public function createBookingForApplication(int $appId, int $accountId, array $input): array
	{
		$app = $this->requireApplication($appId);
		$buildingId = (int) ($app['building_id'] ?? 0);
		$buildingName = $this->repo->fetchBuildingName($buildingId);
		$orgId = (int) $input['organization_id'];
		$groupId = (int) $input['group_id'];

		$errors = $this->checkResources($buildingId, $input['resource_ids']);

		if (!$orgId)
		{
			// The booking itself has no organization field, so its validation would
			// not catch this; the allocation it is made inside needs one.
			$errors['organization_id'][] = lang('booking.Field %1 is required', lang('booking.organization_id'));
		}
		else
		{
			$groupIds = $this->repo->fetchActiveGroupIds($orgId);
			// A single-group organization books as that group (uibooking::add).
			if (!$groupId && count($groupIds) === 1)
			{
				$groupId = $groupIds[0];
			}
			if ($groupId && !in_array($groupId, $groupIds, true))
			{
				$errors['group_id'][] = lang('booking.group_not_in_organization');
			}
		}

		$from = $this->legacyTime($input['from_'], 'Y-m-d H:i:s');
		$to = $this->legacyTime($input['to_'], 'Y-m-d H:i:s');

		// The agegroups are copied with both sexes: the legacy booking form only
		// posts the male count, so it stores the female count as 0. With no
		// participant at all the counts stay empty, as boagegroup::extract_form_data
		// leaves them, so validation asks for the number of participants.
		$rows = $this->repo->fetchAgegroups($appId);
		$hasParticipants = false;
		foreach ($rows as $row)
		{
			if ((int) $row['male'] > 0 || (int) $row['female'] > 0)
			{
				$hasParticipants = true;
			}
		}
		$agegroups = array_map(static function (array $row) use ($hasParticipants): array
		{
			return [
				'agegroup_id' => (int) $row['id'],
				'male'        => $hasParticipants ? (int) $row['male'] : null,
				'female'      => $hasParticipants ? (int) $row['female'] : null,
			];
		}, $rows);

		$booking = [
			'application_id' => $appId,
			'activity_id'    => (int) ($app['activity_id'] ?? 0),
			'group_id'       => $groupId ?: '',
			'season_id'      => $input['season_id'] ?: '',
			'building_id'    => $buildingId,
			'building_name'  => $buildingName,
			'from_'          => $from,
			'to_'            => $to,
			'resources'      => $input['resource_ids'],
			'cost'           => $input['cost'],
			'audience'       => $this->repo->fetchTargetAudienceIds($appId),
			'agegroups'      => $agegroups,
			'skip_bas'       => 0,
			'active'         => '1',
			'completed'      => '0',
			// uibooking::add sets every new booking to remind, whatever is posted.
			'reminder'       => '1',
			'secret'         => bin2hex(random_bytes(16)),
			// Who made it, for audit: the case officer. Only recorded; nothing is sent to them.
			'created_by_account_id' => $accountId,
		];

		$this->addCostHistory($booking, (float) $input['cost']);

		$bookingBo = \CreateObject('booking.bobooking');
		$validation = $this->legacyValidate($bookingBo, $booking);
		// uibooking::add lets a booking overlap an event: it drops that error.
		unset($validation['event']);
		$errors = array_merge_recursive($errors, $validation);
		if ($errors)
		{
			return ['errors' => $errors];
		}

		$allocation = [
			'application_id'  => $appId,
			'organization_id' => $orgId,
			'season_id'       => $booking['season_id'],
			'building_id'     => $buildingId,
			'building_name'   => $buildingName,
			'from_'           => $from,
			'to_'             => $to,
			'resources'       => $booking['resources'],
			'cost'            => $booking['cost'],
			'active'          => '1',
			'completed'       => '0',
		];
		$allocationBo = \CreateObject('booking.boallocation');

		if (!$bookingBo->allow_create($booking) || !$allocationBo->allow_create($allocation))
		{
			throw new RuntimeException('Not allowed to create this booking', 403);
		}

		// The legacy add() joins a transaction that is already open instead of
		// committing its own, so this one covers both inserts. It must be the only
		// one: Db keeps a single flag, so an inner begin/commit would end it early.
		$db = \App\Database\Db::getInstance();
		if ($db->get_transaction())
		{
			throw new RuntimeException('Cannot create the booking inside an open transaction', 500);
		}
		$db->transaction_begin();
		try
		{
			$allocationReceipt = $allocationBo->add($allocation);

			$this->attachPurchaseOrder($allocationReceipt['id'], $appId, $this->currentFullName());

			$booking['allocation_id'] = (int) $allocationReceipt['id'];
			$bookingReceipt = $bookingBo->add($booking);
			$db->transaction_commit();
		}
		catch (\Throwable $e)
		{
			$db->transaction_abort();
			error_log("Creating a booking for application {$appId} failed: " . $e->getMessage());
			throw new RuntimeException('The booking could not be saved', 500);
		}

		$bookingId = (int) $bookingReceipt['id'];
		return [
			'id'            => $bookingId,
			'type'          => 'booking',
			'allocation_id' => $booking['allocation_id'],
			'edit_url'      => '/?menuaction=booking.uibooking.show&id=' . $bookingId,
		];
	}

	private function requireApplication(int $appId): array
	{
		$app = $this->repo->getById($appId);
		if (!$app)
		{
			throw new RuntimeException('Application not found', 404);
		}
		return $app;
	}

	/**
	 * The legacy validation errors for an entity, as {field: [message]}.
	 */
	private function legacyValidate($bo, array $entity): array
	{
		// The validator reads every defined field; an absent one validates like
		// null, so name them all and spare the error log the undefined keys.
		foreach (array_keys($bo->so->get_field_defs()) as $field)
		{
			if (!array_key_exists($field, $entity))
			{
				$entity[$field] = null;
			}
		}

		try
		{
			return $bo->validate($entity);
		}
		catch (\InvalidArgumentException $e)
		{
			// soseason::timespan_within_season throws for a season that does not exist.
			return ['season_id' => [lang('booking.please select a season')]];
		}
	}

	/**
	 * A resource that does not belong to the application's building, as a
	 * validation error. The legacy form only lists the building's resources but
	 * its handler accepts any id.
	 */
	private function checkResources(int $buildingId, array $resourceIds): array
	{
		$allowed = $this->repo->fetchBuildingResourceIds($buildingId);
		foreach ($resourceIds as $resourceId)
		{
			if (!in_array((int) $resourceId, $allowed, true))
			{
				return ['resources' => [lang('booking.resource_not_in_building')]];
			}
		}
		return [];
	}

	/**
	 * One cost history row when the officer set a price, like add_cost_history()
	 * in the legacy allocation and booking forms.
	 */
	private function addCostHistory(array &$entity, float $cost): void
	{
		if ($cost == 0.0)
		{
			return;
		}
		$entity['costs'][] = [
			'time'    => 'now',
			'author'  => $this->currentFullName(),
			'comment' => lang('booking.cost is set'),
			'cost'    => $cost,
		];
	}

	/**
	 * The modal's naive local time ("Y-m-d\TH:i[:s]") in the format the legacy
	 * store expects, or '' when it does not parse, so validation reports it as
	 * missing.
	 */
	private function legacyTime(string $value, string $format): string
	{
		$value = str_replace('T', ' ', trim($value));
		foreach (['Y-m-d H:i:s', 'Y-m-d H:i'] as $inputFormat)
		{
			$time = \DateTime::createFromFormat('!' . $inputFormat, $value);
			if ($time && $time->format($inputFormat) === $value)
			{
				return $time->format($format);
			}
		}
		return '';
	}

	/**
	 * The current user's full name, as the legacy forms write it into cost history.
	 */
	private function currentFullName(): string
	{
		$user = \App\modules\phpgwapi\services\Settings::getInstance()->get('user');
		return (string) ($user['fullname'] ?? '');
	}

	/**
	 * Carry the application's purchase order onto an allocation just created
	 * for it, and price the allocation from the result.
	 *
	 * This mirrors the legacy recurring arm (uiallocation:898-909), which is the
	 * only behaviour that has ever been observed to work end to end: the REST
	 * path had no call site for this at all, so allocations it created were left
	 * at cost 0 with no order and could not be invoiced - the invoicing cron
	 * resolves an allocation's order strictly by
	 * `reservation_type='allocation' AND reservation_id=<id>`
	 * (socompleted_reservation::find_expired_orders), so an allocation carrying
	 * no order is simply never billed.
	 *
	 * sopurchase_order::copy_purchase_order_from_application is relocate-then-
	 * mint by construction: the first call finds the application's still
	 * unplaced order and MOVES it onto this allocation; every later call finds
	 * nothing unplaced and mints a child copy of the parent order instead. So
	 * calling it once per allocation reproduces the legacy outcome - first
	 * member takes the order, the rest get copies - with no ordering logic here.
	 *
	 * It has no guard of its own, though. Branch one self-disarms once the order
	 * has moved, but branch two would mint a fresh duplicate copy on every
	 * re-entry, and a second run over an application is normal rather than
	 * exceptional (the loop above skips occurrences that already exist or that
	 * conflict, so a re-run creates only the gaps). The lookup below is that
	 * guard: an allocation that already carries an order is left alone.
	 */
	private function attachPurchaseOrder(int $allocationId, int $appId, string $author): void
	{
		if ($allocationId <= 0 || $appId <= 0)
		{
			return;
		}

		if ($this->repo->findPurchaseOrderIdForAllocation($allocationId) !== null)
		{
			return;
		}

		$sopurchaseOrder = \CreateObject('booking.sopurchase_order');

		$orderId = $sopurchaseOrder->copy_purchase_order_from_application(
			['application_id' => $appId],
			$allocationId,
			'allocation'
		);

		if (!$orderId)
		{
			return;
		}

		$order = $sopurchaseOrder->get_single_purchase_order($orderId);

		// Test the lines, not the sum. An order with no lines returns no rows at
		// all, so 'sum' is unset rather than zero and assigning it would write
		// NULL to cost. An order that genuinely totals zero is a real price and
		// must still be written.
		if (empty($order['lines']))
		{
			return;
		}

		// Column-scoped writer: it updates bb_allocation.cost and appends the
		// bb_allocation_cost history row in one place, which is what the legacy
		// arm does with add_cost_history() + $allocation['cost'] + bo->update().
		\CreateObject('booking.soallocation')->update_price_only(
			$allocationId,
			(float) $order['sum'],
			$author,
			lang('booking.cost is set')
		);
	}

	/**
	 * The recurrence group a run over this application should write.
	 *
	 * Reuse before mint: the loop above skips occurrences that already exist or
	 * that conflict, so a second run creates only the gaps. Minting
	 * unconditionally would give those gaps a second id and split one series
	 * across two groups - a later cascade would then reach only the half the
	 * scope dialog happened to count.
	 *
	 * More than one distinct id means the application is ALREADY split. There is
	 * no correct answer to pick from here, so the choice is the oldest group and
	 * it is written to the log rather than made silently.
	 */
	private function resolveAllocationGroupId(int $appId): int
	{
		$existing = $this->repo->findAllocationGroupIdsForApplication($appId);

		if (count($existing) > 1)
		{
			error_log(sprintf(
				'booking: application %d carries more than one allocation_group_id (%s); reusing the oldest, %d',
				$appId,
				implode(', ', $existing),
				$existing[0]
			));
		}

		return $existing ? $existing[0] : $this->repo->nextAllocationGroupId();
	}

	// ── Helpers ─────────────────────────────────────────────────────────

	private function norwegianDayName(int $timestamp): string
	{
		// Keys live in the 'common' module; date('w') is Sunday-indexed (0 = Sunday).
		$days = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];
		return lang($days[(int) date('w', $timestamp)]);
	}
}
