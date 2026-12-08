<?php

namespace App\modules\bookingfrontend\controllers\applications;

use App\modules\bookingfrontend\controllers\DocumentController;
use App\modules\bookingfrontend\helpers\ApplicationHelper;
use App\modules\bookingfrontend\helpers\ApplicationDeactivatedException;
use App\modules\bookingfrontend\helpers\NotInCartException;
use App\modules\bookingfrontend\helpers\PriceChoiceException;
use App\helpers\ResponseHelper;
use App\modules\bookingfrontend\helpers\UserHelper;
use App\modules\bookingfrontend\helpers\WebSocketHelper;
use App\modules\booking\models\Document;
use App\modules\bookingfrontend\repositories\ApplicationRepository;
use App\modules\bookingfrontend\repositories\ArticleRepository;
use App\modules\bookingfrontend\services\applications\ApplicationService;
use App\modules\bookingfrontend\services\applications\RecurringSeriesService;
use App\modules\bookingfrontend\services\FreeTimeService;
use App\modules\phpgwapi\security\Sessions;
use App\modules\phpgwapi\services\Log;
use App\modules\phpgwapi\services\Settings;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use App\WebSocket\Services\RedisService;
use Exception;
use RuntimeException;
use OpenApi\Annotations as OA;

/**
 * @OA\Tag(
 *     name="Applications",
 *     description="API Endpoints for Applications"
 * )
 */
class ApplicationController extends DocumentController
{
    private $bouser;
    private $applicationService;
    private $applicationRepository;
    private $articleRepository;
    private $userSettings;
    private ApplicationHelper $applicationHelper;

    public function __construct(ContainerInterface $container)
    {
        parent::__construct(Document::OWNER_APPLICATION);
        $this->bouser = new UserHelper();
        $this->applicationService = new ApplicationService();
        $this->applicationRepository = new ApplicationRepository();
        $this->articleRepository = new ArticleRepository();
        $this->userSettings = Settings::getInstance()->get('user');
        $this->applicationHelper = new ApplicationHelper();
    }

    /**
     * @OA\Get(
     *     path="/bookingfrontend/applications/partials",
     *     summary="Get partial applications for the current session",
     *     tags={"Applications"},
     *     @OA\Response(
     *         response=200,
     *         description="List of partial applications",
     *         @OA\JsonContent(
     *             type="object",
     *             @OA\Property(property="list", type="array", @OA\Items(ref="#/components/schemas/Application")),
     *             @OA\Property(property="total_sum", type="number")
     *         )
     *     )
     * )
     */
    public function getPartials(Request $request, Response $response): Response
    {
        try {
            $session = Sessions::getInstance();
            $session_id = $session->get_session_id();

            if (empty($session_id)) {
                return ResponseHelper::sendErrorResponse(
                    ['error' => 'No active session'],
                    400
                );
            }
            $applications = $this->applicationService->getPartialApplications($session_id);
            $total_sum = $this->applicationService->calculateTotalSum($applications);

            $responseData = [
                'list' => $applications,
                'total_sum' => $total_sum
            ];

            $response->getBody()->write(json_encode($responseData));
            return $response->withHeader('Content-Type', 'application/json');
        } catch (Exception $e) {
            $error = "Error fetching partial applications: " . $e->getMessage();
            return ResponseHelper::sendErrorResponse(
                ['error' => $error],
                500
            );
        }
    }

    /**
     * @OA\Get(
     *     path="/bookingfrontend/applications",
     *     summary="Get all applications for the current user",
     *     tags={"Applications"},
     *     @OA\Parameter(
     *         name="include_organizations",
     *         in="query",
     *         required=false,
     *         description="Include applications from organizations the user belongs to",
     *         @OA\Schema(type="boolean", default=false)
     *     ),
     *     @OA\Parameter(
     *         name="test_application_id",
     *         in="query",
     *         required=false,
     *         description="Test why a specific application ID would be included or excluded from results",
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="List of applications",
     *         @OA\JsonContent(
     *             type="object",
     *             @OA\Property(property="list", type="array", @OA\Items(ref="#/components/schemas/Application")),
     *             @OA\Property(property="total_sum", type="number")
     *         )
     *     ),
     *     @OA\Response(
     *         response=401,
     *         description="User not authenticated"
     *     )
     * )
     */
    public function getApplications(Request $request, Response $response): Response
    {
        try {
            $bouser = new UserHelper();

            if (!$bouser->is_logged_in()) {
                return ResponseHelper::sendErrorResponse(
                    ['error' => 'User not authenticated'],
                    401
                );
            }

            $ssn = $bouser->ssn;
            if (empty($ssn)) {
                return ResponseHelper::sendErrorResponse(
                    ['error' => 'No SSN found for user'],
                    400
                );
            }

            // Get query parameters
            $queryParams = $request->getQueryParams();
            $includeOrganizations = isset($queryParams['include_organizations']) &&
                                   filter_var($queryParams['include_organizations'], FILTER_VALIDATE_BOOLEAN);
            $testApplicationId = isset($queryParams['test_application_id']) ? (int)$queryParams['test_application_id'] : null;

            $applications = $this->applicationService->getApplicationsBySsn($ssn, $includeOrganizations);

            $responseData = [
                'list' => $applications,
            ];

            // Handle test_application_id parameter for debugging
            // if ($testApplicationId) {
            //     $testResult = $this->analyzeApplicationInclusion($testApplicationId, $ssn, $includeOrganizations);
            //     $responseData['test_result'] = $testResult;
            // }

            $response->getBody()->write(json_encode($responseData));
            return $response->withHeader('Content-Type', 'application/json');
        } catch (Exception $e) {
            $error = "Error fetching applications: " . $e->getMessage();
            return ResponseHelper::sendErrorResponse(
                ['error' => $error],
                500
            );
        }
    }

    /**
     * @OA\Get(
     *     path="/bookingfrontend/applications/{id}",
     *     summary="Get a specific application by ID",
     *     description="Returns a specific application if the user has access to it, or if the correct secret is provided.",
     *     tags={"Applications"},
     *     @OA\Parameter(
     *         name="id",
     *         in="path",
     *         required=true,
     *         description="ID of the application to retrieve",
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\Parameter(
     *         name="secret",
     *         in="query",
     *         required=false,
     *         description="Secret key that can be used to access the application without authentication",
     *         @OA\Schema(type="string")
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Application details",
     *         @OA\JsonContent(ref="#/components/schemas/Application")
     *     ),
     *     @OA\Response(
     *         response=403,
     *         description="Unauthorized to view this application"
     *     ),
     *     @OA\Response(
     *         response=404,
     *         description="Application not found"
     *     )
     * )
     */
    public function getApplicationById(Request $request, Response $response, array $args): Response
    {
        try {
            $id = (int)$args['id'];

            // Get the application with basic data first
            $application = $this->applicationService->getApplicationById($id);
            if (!$application) {
                return ResponseHelper::sendErrorResponse(
                    ['error' => 'Application not found'],
                    404
                );
            }

            // Check if user can access this application (supports secret parameter and user access)
            if (!$this->applicationHelper->canViewApplication($application, $request)) {
                return ResponseHelper::sendErrorResponse(
                    ['error' => 'Unauthorized to view this application'],
                    403
                );
            }

            // User has access - get full application data
            $fullApplication = $this->applicationService->getFullApplication($id);
            if (!$fullApplication) {
                return ResponseHelper::sendErrorResponse(
                    ['error' => 'Application details not found'],
                    404
                );
            }

            // Return the complete application data
			return ResponseHelper::sendJSONResponse($fullApplication->serialize(['user_ssn' => $this->bouser->ssn]));

        } catch (Exception $e) {
            return ResponseHelper::sendErrorResponse(
                ['error' => "Error retrieving application: " . $e->getMessage()],
                500
            );
        }
    }

    /**
     * @OA\Get(
     *     path="/bookingfrontend/applications/{id}/recurring-series",
     *     summary="Get every occurrence of a recurring application, with its status",
     *     description="The case officer's recurring preview as the applicant may see it: each occurrence, whether a time is allocated for it, and the application's own elements placed on it. Same access as the application itself.",
     *     tags={"Applications"},
     *     @OA\Parameter(
     *         name="id",
     *         in="path",
     *         required=true,
     *         description="ID of the recurring application",
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\Parameter(
     *         name="secret",
     *         in="query",
     *         required=false,
     *         description="Secret key that can be used to access the application without authentication",
     *         @OA\Schema(type="string")
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="The series",
     *         @OA\JsonContent(
     *             type="object",
     *             @OA\Property(property="application_id", type="integer"),
     *             @OA\Property(property="interval_weeks", type="integer"),
     *             @OA\Property(property="occurrences", type="array", @OA\Items(
     *                 type="object",
     *                 @OA\Property(property="from_", type="string", format="date-time"),
     *                 @OA\Property(property="to_", type="string", format="date-time"),
     *                 @OA\Property(property="status", type="string", enum={"allocated", "rejected", "cancelled", "withdrawn", "not_allocated", "awaiting"}),
     *                 @OA\Property(property="elements", type="array", @OA\Items(ref="#/components/schemas/RecurringSeriesElement"))
     *             )),
     *             @OA\Property(property="outside_series", type="array", @OA\Items(ref="#/components/schemas/RecurringSeriesElement"))
     *         )
     *     ),
     *     @OA\Response(response=400, description="The application is not recurring, or has no date"),
     *     @OA\Response(response=403, description="Unauthorized to view this application"),
     *     @OA\Response(response=404, description="Application not found")
     * )
     * @OA\Schema(
     *     schema="RecurringSeriesElement",
     *     type="object",
     *     @OA\Property(property="type", type="string", enum={"allocation", "event", "booking"}),
     *     @OA\Property(property="id", type="integer"),
     *     @OA\Property(property="active", type="boolean"),
     *     @OA\Property(property="from_", type="string", format="date-time", nullable=true),
     *     @OA\Property(property="to_", type="string", format="date-time", nullable=true)
     * )
     */
    public function getRecurringSeries(Request $request, Response $response, array $args): Response
    {
        try {
            $id = (int)$args['id'];

            $application = $this->applicationService->getApplicationById($id);
            if (!$application) {
                return ResponseHelper::sendErrorResponse(
                    ['error' => 'Application not found'],
                    404
                );
            }

            // The guard of the application itself (getApplicationById), before anything about
            // the series is computed: the owner, a delegate of the owning organization, or the
            // application's secret.
            if (!$this->applicationHelper->canViewApplication($application, $request)) {
                return ResponseHelper::sendErrorResponse(
                    ['error' => 'Unauthorized to view this application'],
                    403
                );
            }

            $series = (new RecurringSeriesService())->getSeries($id, (string)$application['status']);
            return ResponseHelper::sendJSONResponse($series);

        } catch (RuntimeException $e) {
            // The recurring preview's own refusals: not recurring or no date (400), gone (404).
            $code = in_array($e->getCode(), [400, 404], true) ? $e->getCode() : 500;
            return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], $code);
        } catch (Exception $e) {
            return ResponseHelper::sendErrorResponse(
                ['error' => "Error retrieving recurring series: " . $e->getMessage()],
                500
            );
        }
    }

    /**
     * @OA\Delete(
     *     path="/bookingfrontend/applications/{id}",
     *     summary="Delete a partial application",
     *     tags={"Applications"},
     *     @OA\Parameter(
     *         name="id",
     *         in="path",
     *         required=true,
     *         description="ID of the application to delete",
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Application successfully deleted",
     *         @OA\JsonContent(
     *             type="object",
     *             @OA\Property(property="deleted", type="boolean")
     *         )
     *     ),
     *     @OA\Response(
     *         response=400,
     *         description="Invalid input"
     *     ),
     *     @OA\Response(
     *         response=404,
     *         description="Application not found"
     *     )
     * )
     */
    public function deletePartial(Request $request, Response $response, array $args): Response
    {
        try {
            $id = (int)$args['id'];

            // Get the application to check permissions
            $application = $this->applicationService->getApplicationById($id);
            if (!$application) {
                return ResponseHelper::sendErrorResponse(
                    ['error' => 'Application not found'],
                    404
                );
            }

            // Verify permissions
            if (!$this->applicationHelper->canModifyApplication($application, $request)) {
                return ResponseHelper::sendErrorResponse(
                    ['error' => 'Unauthorized to delete this application'],
                    403
                );
            }


            // Fetch detailed application information for notifications and block clearing
            $dates = $this->applicationService->applicationRepository->fetchDates($id);
            $resources = $this->applicationService->applicationRepository->fetchResources($id);

            // Enforce cancellation deadline for submitted applications (not drafts)
            $status = $application['status'] ?? '';
            if ($status !== 'NEWPARTIAL1' && !empty($dates) && !empty($resources)) {
                $earliestFrom = null;
                foreach ($dates as $date) {
                    $from = new \DateTime($date['from_'], new \DateTimeZone('Europe/Oslo'));
                    if ($earliestFrom === null || $from < $earliestFrom) {
                        $earliestFrom = $from;
                    }
                }

                if ($earliestFrom) {
                    $now = new \DateTime('now', new \DateTimeZone('Europe/Oslo'));
                    foreach ($resources as $resource) {
                        $deadlineSeconds = self::deadlineToSeconds(
                            $resource['cancellation_deadline_value'] ?? null,
                            $resource['cancellation_deadline_unit'] ?? null
                        );
                        if ($deadlineSeconds > 0) {
                            $cutoff = (clone $earliestFrom)->modify("-{$deadlineSeconds} seconds");
                            if ($now > $cutoff) {
                                return ResponseHelper::sendErrorResponse(
                                    ['error' => 'Cancellation deadline has passed for this booking'],
                                    409
                                );
                            }
                        }
                    }
                }
            }

            // Store building and resource data for notifications before deletion
            $buildingId = $application['building_id'] ?? null;
            $resourceIds = array_column($resources, 'id');
            $resourceId = !empty($resourceIds) ? $resourceIds[0] : null;
            $from = !empty($dates) ? $dates[0]['from_'] : null;
            $to = !empty($dates) ? $dates[0]['to_'] : null;

            $deleted = $this->applicationService->deletePartial($id);

            // Clear blocks for this application
            if ($deleted && $application && !empty($application['session_id'])) {
                try {
                    $sessionId = $application['session_id'];

                    // Clear blocks for each resource and date
                    foreach ($resources as $resource) {
                        foreach ($dates as $date) {
                            $this->applicationService->clearBlocksAndLocks(
                                (int)$resource['id'],
                                $date['from_'],
                                $date['to_'],
                                $sessionId
                            );
                        }
                    }

                    error_log("Blocks cleared for deleted application {$id}");
                } catch (\Exception $e) {
                    // Log but continue, as the application is already deleted
                    error_log("Error clearing blocks for deleted application {$id}: " . $e->getMessage());
                }
            }

            // Send WebSocket notifications about the freed timeslot
            if ($deleted) {
                try {
                    // Offload all WebSocket notifications to a forked process
                    WebSocketHelper::forkNotification(function() use ($buildingId, $resourceId, $from, $to, $id, $resourceIds) {
                        try {
                            // Notify about timeslot changes if we have the necessary data
                            if ($buildingId && $resourceId && $from && $to) {
                                // Notify the relevant entity rooms that overlap status has changed
                                $this->notifyTimeslotChanged(
                                    (int)$buildingId,
                                    (int)$resourceId,
                                    $from,
                                    $to,
                                    $id
                                );
                            }

                            // Get timeslots affected by the application deletion
                            $startDate = new \DateTime($from, new \DateTimeZone('Europe/Oslo'));
                            $endDate = new \DateTime($to, new \DateTimeZone('Europe/Oslo'));

                            // Dates for fetching overlapped timeslots - use a wider range to catch all affected
                            $queryStartDate = clone $startDate;
                            $queryStartDate->modify('-1 day')->setTime(0, 0, 0); // Start one day before

                            $queryEndDate = clone $endDate;
                            $queryEndDate->modify('+1 day')->setTime(23, 59, 59); // End one day after

                            // Fetch the affected timeslots with fresh data after deletion
                            $affectedTimeslots = [];
                            if (is_array($resourceIds) && !empty($resourceIds)) {
                                foreach ($resourceIds as $resId) {
                                    $timeslots = $this->getAffectedTimeslots($buildingId, (int)$resId, $queryStartDate, $queryEndDate);
                                    if (!empty($timeslots)) {
                                        $affectedTimeslots[$resId] = $timeslots;
                                    }
                                }
                            }

                            // Send dedicated notifications to rooms about application deletion
                            if ($buildingId) {
                                WebSocketHelper::sendEntityNotification(
                                    'building',
                                    (int)$buildingId,
                                    'Application deleted',
                                    'deleted',
                                    [
                                        'application_id' => $id,
                                        'from' => $from,
                                        'to' => $to,
                                        'affected_timeslots' => $affectedTimeslots,
                                        'change_type' => 'deletion'
                                    ]
                                );
                            }

                            // Notify each resource's room about the application deletion
                            if (is_array($resourceIds) && !empty($resourceIds)) {
                                foreach ($resourceIds as $resId) {
                                    WebSocketHelper::sendEntityNotification(
                                        'resource',
                                        (int)$resId,
                                        'Application deleted',
                                        'deleted',
                                        [
                                            'application_id' => $id,
                                            'from' => $from,
                                            'to' => $to,
                                            'affected_timeslots' => isset($affectedTimeslots[$resId]) ? $affectedTimeslots[$resId] : [],
                                            'resource_id' => (int)$resId,
                                            'change_type' => 'deletion'
                                        ]
                                    );
                                }
                            }
                        } catch (Exception $innerException) {
                            // Log errors from the forked process
                            error_log("Error in forked WebSocket notification process: " . $innerException->getMessage());
                        }
                    });

                    // Log that notifications were forked
                    error_log("WebSocket notifications for application deletion #{$id} offloaded to forked process");

                } catch (Exception $wsException) {
                    // Log but don't interrupt the response flow
                    error_log("WebSocket notification error in deletePartial: " . $wsException->getMessage());
                }
            }
            WebSocketHelper::triggerPartialApplicationsUpdate();

            $response->getBody()->write(json_encode(['deleted' => $deleted]));
            return $response->withStatus(200)
                ->withHeader('Content-Type', 'application/json');

        } catch (Exception $e) {
            return ResponseHelper::sendErrorResponse(
                ['error' => "Error deleting application: " . $e->getMessage()],
                500
            );
        }
    }


    /**
     * @OA\Post(
     *     path="/bookingfrontend/applications/partials",
     *     summary="Create a new partial application",
     *     tags={"Applications"},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             ref="#/components/schemas/Application",
     *             @OA\Property(
     *                 property="articles",
     *                 type="array",
     *                 @OA\Items(
     *                     type="object",
     *                     @OA\Property(property="id", type="integer", description="Article mapping ID"),
     *                     @OA\Property(property="quantity", type="integer", description="Quantity ordered"),
     *                     @OA\Property(property="parent_id", type="integer", nullable=true, description="Optional parent mapping ID for sub-items"),
     *                     @OA\Property(property="price_id", type="integer", nullable=true, description="The resource's chosen price (a price_options[].price_id from /applications/articles); only for the resource itself")
     *                 )
     *             ),
     *             @OA\Property(
     *                 property="recurring_info",
     *                 type="object",
     *                 nullable=true,
     *                 description="Recurring booking settings",
     *                 @OA\Property(property="repeat_until", type="string", format="date", description="End date for repetition (YYYY-MM-DD)"),
     *                 @OA\Property(property="field_interval", type="integer", description="Week intervals between repetitions (default: 1)"),
     *                 @OA\Property(property="outseason", type="boolean", description="Allow repetition beyond season end")
     *             )
     *         )
     *     ),
     *     @OA\Response(
     *         response=201,
     *         description="Partial application created",
     *         @OA\JsonContent(
     *             type="object",
     *             @OA\Property(property="id", type="integer"),
     *             @OA\Property(property="message", type="string")
     *         )
     *     ),
     *     @OA\Response(
     *         response=400,
     *         description="Invalid input or missing session"
     *     ),
     *     @OA\Response(
     *         response=422,
     *         description="Refused price choice: {error, errors, code: price_choice_required|price_choice_invalid, article_mapping_id}"
     *     )
     * )
     */
    public function createPartial(Request $request, Response $response): Response
    {
        try {
            $session = Sessions::getInstance();
            $session_id = $session->get_session_id();

            if (empty($session_id)) {
                return ResponseHelper::sendErrorResponse(
                    ['error' => 'No active session'],
                    400
                );
            }

            $data = json_decode($request->getBody()->getContents(), true);
            if (!$data) {
                return ResponseHelper::sendErrorResponse(
                    ['error' => 'Invalid JSON data'],
                    400
                );
            }

            // POST always creates a new partial; an existing one is changed through PATCH /partials/{id}.
            // The order is built from `articles` alone.
            unset($data['id'], $data['purchase_order']);

            // Add required application data
            $data['owner_id'] = $this->userSettings['account_id'];
            $data['session_id'] = $session_id;
            $data['status'] = 'NEWPARTIAL1';
            $data['active'] = '1';
            $data['created'] = 'now';

            // Handle recurring_info - convert object to JSON string for database storage
            if (isset($data['recurring_info']) && is_array($data['recurring_info'])) {
                $data['recurring_info'] = json_encode($data['recurring_info']);
            } elseif (isset($data['recurring_info']) && empty($data['recurring_info'])) {
                $data['recurring_info'] = null;
            }

            // Add dummy data for required fields
            $this->populateDummyData($data);

            $id = $this->applicationService->savePartialApplication($data);

            $responseData = [
                'id' => $id,
                'message' => 'Partial application created successfully'
            ];

            // WebSocket notification disabled for partial applications
            // try {
            //     $resourceId = isset($data['resources']) && !empty($data['resources']) ? $data['resources'][0] : null;
            //     // Use async notification with forking for better performance
            //     WebSocketHelper::forkNotification(function() use ($id, $resourceId) {
            //         WebSocketHelper::notifyPartialApplicationCreated($id, $resourceId);
            //     });
            //     error_log("WebSocket notification for application creation #{$id} offloaded to forked process");
            // } catch (Exception $e) {
            //     // Log but don't interrupt flow
            //     error_log("WebSocket notification error: " . $e->getMessage());
            // }
            WebSocketHelper::triggerPartialApplicationsUpdate($session_id);

            $response->getBody()->write(json_encode($responseData));
            return $response->withStatus(201)
                ->withHeader('Content-Type', 'application/json');
        } catch (ApplicationDeactivatedException $e) {
            // «Deaktiver søknad» is set on a resource or its building; nothing was changed (ref #1567)
            return ResponseHelper::sendErrorResponse($e->toResponseBody(), 422);
        } catch (PriceChoiceException $e) {
            return ResponseHelper::sendErrorResponse($e->toResponseBody(), 422);
        } catch (Exception $e) {
            return ResponseHelper::sendErrorResponse(
                ['error' => "Error creating partial application: " . $e->getMessage()],
                500
            );
        }
    }

    /**
     * @OA\Put(
     *     path="/bookingfrontend/applications/partials/{id}",
     *     summary="Replace an existing partial application",
     *     tags={"Applications"},
     *     @OA\Parameter(
     *         name="id",
     *         in="path",
     *         required=true,
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             ref="#/components/schemas/Application",
     *             @OA\Property(
     *                 property="articles",
     *                 type="array",
     *                 @OA\Items(
     *                     type="object",
     *                     @OA\Property(property="id", type="integer", description="Article mapping ID"),
     *                     @OA\Property(property="quantity", type="integer", description="Quantity ordered"),
     *                     @OA\Property(property="parent_id", type="integer", nullable=true, description="Optional parent mapping ID for sub-items"),
     *                     @OA\Property(property="price_id", type="integer", nullable=true, description="The resource's chosen price (a price_options[].price_id from /applications/articles); only for the resource itself")
     *                 )
     *             )
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Application updated successfully"
     *     ),
     *     @OA\Response(
     *         response=403,
     *         description="The caller may not modify this application, or it is no longer in the cart (stored status other than NEWPARTIAL1); nothing is changed"
     *     ),
     *     @OA\Response(
     *         response=422,
     *         description="Refused price choice: {error, errors, code: price_choice_required|price_choice_invalid, article_mapping_id}"
     *     )
     * )
     */
    public function updatePartial(Request $request, Response $response, array $args): Response
    {
        try {
            $id = (int)$args['id'];

            // Get the application to check permissions
            $application = $this->applicationService->getApplicationById($id);
            if (!$application) {
                return ResponseHelper::sendErrorResponse(
                    ['error' => 'Application not found'],
                    404
                );
            }

            // Verify permissions
            if (!$this->applicationHelper->canModifyApplication($application, $request)) {
                return ResponseHelper::sendErrorResponse(
                    ['error' => 'Unauthorized to modify this application'],
                    403
                );
            }

            $data = json_decode($request->getBody()->getContents(), true);
            if (!$data) {
                return ResponseHelper::sendErrorResponse(
                    ['error' => 'Invalid JSON data'],
                    400
                );
            }

            // Only an application still in the cart is changed: the service decides that on the locked row, inside the
            // transaction that writes (NotInCartException, answered below), not from the row read above
            $data['id'] = $id;
            $this->applicationService->savePartialApplication($data);
            WebSocketHelper::triggerPartialApplicationsUpdate();

            $response->getBody()->write(json_encode([
                'message' => 'Application updated successfully'
            ]));
            return $response->withStatus(200)
                ->withHeader('Content-Type', 'application/json');


        } catch (ApplicationDeactivatedException $e) {
            // «Deaktiver søknad» is set on a resource or its building; nothing was changed (ref #1567)
            return ResponseHelper::sendErrorResponse($e->toResponseBody(), 422);
        } catch (NotInCartException $e) {
            return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], 403);
        } catch (PriceChoiceException $e) {
            return ResponseHelper::sendErrorResponse($e->toResponseBody(), 422);
        } catch (Exception $e) {
            return ResponseHelper::sendErrorResponse(
                ['error' => "Error updating application: " . $e->getMessage()],
                500
            );
        }
    }


    /**
     * @OA\Patch(
     *     path="/bookingfrontend/applications/partials/{id}",
     *     summary="Partially update an application",
     *     tags={"Applications"},
     *     @OA\Parameter(
     *         name="id",
     *         in="path",
     *         required=true,
     *         description="ID of the application to update",
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             type="object",
     *             @OA\Property(property="name", type="string"),
     *             @OA\Property(property="contact_name", type="string"),
     *             @OA\Property(property="contact_email", type="string"),
     *             @OA\Property(property="contact_phone", type="string"),
     *             @OA\Property(property="parent_id", type="integer", nullable=true, description="The application this one is combined under, or null for none; only an application the caller may modify"),
     *             @OA\Property(
     *                 property="resources",
     *                 type="array",
     *                 description="Complete replacement of resources",
     *                 @OA\Items(type="integer")
     *             ),
     *             @OA\Property(
     *                 property="dates",
     *                 type="array",
     *                 description="Update existing dates (with id) or create new ones (without id)",
     *                 @OA\Items(
     *                     type="object",
     *                     @OA\Property(property="id", type="integer"),
     *                     @OA\Property(property="from_", type="string", format="date-time"),
     *                     @OA\Property(property="to_", type="string", format="date-time")
     *                 )
     *             ),
     *             @OA\Property(
     *                 property="articles",
     *                 type="array",
     *                 description="Complete replacement of articles",
     *                 @OA\Items(
     *                     type="object",
     *                     @OA\Property(property="id", type="integer", description="Article mapping ID"),
     *                     @OA\Property(property="quantity", type="integer", description="Quantity ordered"),
     *                     @OA\Property(property="parent_id", type="integer", nullable=true, description="Optional parent mapping ID for sub-items"),
     *                     @OA\Property(property="price_id", type="integer", nullable=true, description="The resource's chosen price (a price_options[].price_id from /applications/articles); only for the resource itself")
     *                 )
     *             ),
     *             @OA\Property(
     *                 property="recurring_info",
     *                 type="object",
     *                 nullable=true,
     *                 description="Recurring booking settings",
     *                 @OA\Property(property="repeat_until", type="string", format="date", description="End date for repetition (YYYY-MM-DD)"),
     *                 @OA\Property(property="field_interval", type="integer", description="Week intervals between repetitions (default: 1)"),
     *                 @OA\Property(property="outseason", type="boolean", description="Allow repetition beyond season end")
     *             )
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Application updated successfully",
     *         @OA\JsonContent(
     *             type="object",
     *             @OA\Property(property="message", type="string")
     *         )
     *     ),
     *     @OA\Response(
     *         response=400,
     *         description="Invalid input"
     *     ),
     *     @OA\Response(
     *         response=403,
     *         description="The caller may not modify this application, it is no longer in the cart (stored status other than NEWPARTIAL1), or parent_id is neither null nor an application the caller may modify; nothing is changed"
     *     ),
     *     @OA\Response(
     *         response=404,
     *         description="Application not found"
     *     ),
     *     @OA\Response(
     *         response=422,
     *         description="Refused price choice: {error, errors, code: price_choice_required|price_choice_invalid, article_mapping_id}"
     *     )
     * )
     */
    public function patchApplication(Request $request, Response $response, array $args): Response
    {
        try {
            $id = (int)$args['id'];

            // Get the application to check permissions
            $application = $this->applicationService->getApplicationById($id);
            if (!$application) {
                return ResponseHelper::sendErrorResponse(
                    ['error' => 'Application not found'],
                    404
                );
            }

            // Verify permissions
            if (!$this->applicationHelper->canModifyApplication($application, $request)) {
                return ResponseHelper::sendErrorResponse(
                    ['error' => 'Unauthorized to modify this application'],
                    403
                );
            }

            $data = json_decode($request->getBody()->getContents(), true);
            if (!$data) {
                return ResponseHelper::sendErrorResponse(
                    ['error' => 'Invalid JSON data'],
                    400
                );
            }

            // A citizen's PATCH never changes the status: that is the checkout's (checkoutPartials, the Vipps
            // finalisation) and the case officer's. It is dropped HERE, from the body, and not from the
            // repository's $allowedFields: the checkout sets NEW/ACCEPTED/REJECTED through that same method.
            // Ignored, not refused, so a client that still sends one keeps the rest of its patch.
            unset($data['status']);

            // Nor does it say whose application this is: customer_ssn is the SESSION's, stamped by the checkout and by the
            // Vipps payment (ApplicationService::updateApplicationsWithContactInfo), never taken from a body (operator
            // ruling 2026-11-25). Dropped HERE for the same reason as the status: the repository's $allowedFields keeps
            // 'customer_ssn' because that same method is what writes the session's. Ignored, not refused, as above.
            // (updatePartial, the PUT, needs no such line: the UPDATE in ApplicationRepository::updateApplication names
            // its columns and customer_ssn is not one of them.)
            unset($data['customer_ssn']);

            // PATCH only links to an application the caller may modify, by the same check as above, or to none
            // (null). Any other parent_id is refused before anything is changed, with one answer for every case.
            if (is_array($data) && array_key_exists('parent_id', $data) && $data['parent_id'] !== null) {
                $parentId = $data['parent_id'];
                if (is_string($parentId) && preg_match('/^[1-9][0-9]{0,9}\z/', $parentId) === 1) {
                    $parentId = (int)$parentId;
                }
                $parent = is_int($parentId) && $parentId >= 1 && $parentId <= 2147483647
                    ? $this->applicationService->getApplicationById($parentId)
                    : null;
                if (!$parent || !$this->applicationHelper->canModifyApplication($parent, $request)) {
                    return ResponseHelper::sendErrorResponse(
                        ['error' => 'Link to parent application refused'],
                        403
                    );
                }
                $data['parent_id'] = $parentId;
            }

            // Handle recurring_info - convert object to JSON string for database storage
            if (isset($data['recurring_info'])) {
                if (is_array($data['recurring_info']) && !empty($data['recurring_info'])) {
                    $data['recurring_info'] = json_encode($data['recurring_info']);
                } elseif (empty($data['recurring_info'])) {
                    $data['recurring_info'] = null;
                }
                // If already a string, leave as-is
            }

            $data['id'] = $id;
            $this->applicationService->patchApplication($data);
            WebSocketHelper::triggerPartialApplicationsUpdate();

            $response->getBody()->write(json_encode([
                'message' => 'Application updated successfully'
            ]));
            return $response->withStatus(200)
                ->withHeader('Content-Type', 'application/json');

        } catch (ApplicationDeactivatedException $e) {
            // «Deaktiver søknad» is set on a resource or its building; nothing was changed (ref #1567)
            return ResponseHelper::sendErrorResponse($e->toResponseBody(), 422);
        } catch (NotInCartException $e) {
            return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], 403);
        } catch (PriceChoiceException $e) {
            return ResponseHelper::sendErrorResponse($e->toResponseBody(), 422);
        } catch (Exception $e) {
            return ResponseHelper::sendErrorResponse(
                ['error' => "Error updating application: " . $e->getMessage()],
                500
            );
        }
    }





    /**
     * Analyze why a specific application would be included or excluded from the base query
     * This matches the exact logic in ApplicationRepository::getApplicationsBySsnAndOrganizations
     */
    private function analyzeApplicationInclusion(int $applicationId, string $userSsn, bool $includeOrganizations): array
    {
        try {
            // Get the application details
            $application = $this->applicationService->getApplicationById($applicationId);
            
            if (!$application) {
                return [
                    'application_id' => $applicationId,
                    'found' => false,
                    'reason' => 'Application not found in database',
                    'included' => false
                ];
            }

            $reasons = [];
            $included = false;

            // First check: NEWPARTIAL1 status exclusion (applies to all)
            if (isset($application['status']) && $application['status'] === 'NEWPARTIAL1') {
                return [
                    'application_id' => $applicationId,
                    'found' => true,
                    'included' => false,
                    'reasons' => ['Application excluded because status is NEWPARTIAL1'],
                    'application_data' => [
                        'status' => $application['status'],
                        'customer_ssn' => $application['customer_ssn'] ?? null,
                        'customer_organization_id' => $application['customer_organization_id'] ?? null,
                        'customer_organization_number' => $application['customer_organization_number'] ?? null
                    ]
                ];
            }

            // Check personal applications: customer_ssn = user_ssn
            if (isset($application['customer_ssn']) && $application['customer_ssn'] === $userSsn) {
                $reasons[] = 'Included as personal application (customer_ssn matches user SSN)';
                $included = true;
            }

            // Check organization applications if includeOrganizations is true
            if ($includeOrganizations) {
                // Use the same approach as /user endpoint - create proper User model
                $bouser = UserHelper::fromSSN($userSsn);
                $userModel = new \App\modules\bookingfrontend\models\User($bouser);
                $userOrganizations = $userModel->delegates ?? [];
                
                if (!empty($userOrganizations)) {
                    $orgIds = [];
                    $orgNumbers = [];
                    
                    // Extract organization IDs and numbers (same as repository logic)
                    foreach ($userOrganizations as $org) {
                        if (!empty($org['org_id'])) {
                            $orgIds[] = $org['org_id'];
                        }
                        if (!empty($org['organization_number'])) {
                            $orgNumbers[] = $org['organization_number'];
                        }
                    }
                    
                    // Check customer_organization_id match
                    if (!empty($orgIds) && isset($application['customer_organization_id']) && 
                        in_array($application['customer_organization_id'], $orgIds)) {
                        $reasons[] = 'Included as organization application (customer_organization_id matches user org membership)';
                        $included = true;
                    }
                    
                    // Check customer_organization_number match 
                    if (!empty($orgNumbers) && isset($application['customer_organization_number']) && 
                        in_array($application['customer_organization_number'], $orgNumbers)) {
                        
                        // Repository excludes duplicates: (customer_ssn IS NULL OR customer_ssn != :ssn2)
                        if (empty($application['customer_ssn']) || $application['customer_ssn'] !== $userSsn) {
                            $reasons[] = 'Included as organization application (customer_organization_number matches user org membership)';
                            $included = true;
                        } else {
                            $reasons[] = 'Organization match found but excluded to prevent duplicate (already included via SSN)';
                        }
                    }
                    
                    if (!$included && !empty($userOrganizations)) {
                        $reasons[] = 'Not included via organizations - no match with user organization IDs: [' . 
                                    implode(', ', $orgIds) . '] or numbers: [' . implode(', ', $orgNumbers) . ']';
                    }
                } else {
                    $reasons[] = 'User has no organization memberships';
                }
            } else {
                $reasons[] = 'Organization applications not checked (include_organizations=false)';
            }
            
            if (!$included) {
                $reasons[] = 'Application not included - no matching criteria';
            }

            // Get user organizations for the response using same approach as /user endpoint
            $bouser = UserHelper::fromSSN($userSsn);
            $userModel = new \App\modules\bookingfrontend\models\User($bouser);
            $userOrganizations = $userModel->delegates ?? [];
            
            return [
                'application_id' => $applicationId,
                'found' => true,
                'included' => $included,
                'reasons' => $reasons,
                'query_logic' => [
                    'personal_check' => 'customer_ssn = ' . $userSsn,
                    'org_check_enabled' => $includeOrganizations,
                    'status_filter' => 'status != NEWPARTIAL1'
                ],
                'user_organizations' => $userOrganizations,
                'application_data' => [
                    'id' => $application['id'] ?? null,
                    'customer_ssn' => $application['customer_ssn'] ?? null,
                    'customer_organization_id' => $application['customer_organization_id'] ?? null,
                    'customer_organization_number' => $application['customer_organization_number'] ?? null,
                    'status' => $application['status'] ?? null,
                    'active' => $application['active'] ?? null
                ]
            ];

        } catch (Exception $e) {
            return [
                'application_id' => $applicationId,
                'found' => false,
                'reason' => 'Error analyzing application: ' . $e->getMessage(),
                'included' => false
            ];
        }
    }

    /**
     * Helper function to populate required dummy data
     */
    private function populateDummyData(array &$data): void
    {
        $dummyFields = [
            'contact_name' => 'dummy',
            'contact_phone' => 'dummy',
            'responsible_city' => 'dummy',
            'responsible_street' => 'dummy',
            'contact_email' => 'dummy@example.com',
            'contact_email2' => 'dummy@example.com',
            'responsible_zip_code' => '0000',
            'customer_identifier_type' => 'organization_number',
            'customer_organization_number' => ''
        ];

        foreach ($dummyFields as $field => $value) {
            if (!isset($data[$field])) {
                $data[$field] = $value;
            }
        }
    }


    /**
     * @OA\Get(
     *     path="/bookingfrontend/applications/{id}/documents",
     *     summary="List the documents of an application",
     *     description="Only for whoever may view the application, as GET /bookingfrontend/applications/{id}: with its secret, from the session of its partial, or as the logged-in applicant or a delegate of its organisation.",
     *     tags={"Applications"},
     *     @OA\Parameter(name="id", in="path", description="ID of the application", required=true, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="secret", in="query", description="The application's secret, for access without a login", required=false, @OA\Schema(type="string")),
     *     @OA\Parameter(name="type", in="query", description="Document categories, comma-separated, or 'images'", required=false, @OA\Schema(type="string")),
     *     @OA\Response(response=200, description="List of documents", @OA\JsonContent(type="array", @OA\Items(ref="#/components/schemas/Document"))),
     *     @OA\Response(response=403, description="Unauthorized to view this application"),
     *     @OA\Response(response=404, description="Application not found")
     * )
     */
    public function getDocuments(Request $request, Response $response, array $args): Response
    {
        try {
            $application = $this->applicationService->getApplicationById((int)$args['id']);
        } catch (Exception $e) {
            return ResponseHelper::sendErrorResponse(['error' => 'Error fetching documents'], 500);
        }
        if (!$application) {
            return ResponseHelper::sendErrorResponse(['error' => 'Application not found'], 404);
        }

        if (!$this->applicationHelper->canViewApplication($application, $request)) {
            return ResponseHelper::sendErrorResponse(['error' => 'Unauthorized to view this application'], 403);
        }

        return parent::getDocuments($request, $response, $args);
    }

    /**
     * @OA\Get(
     *     path="/bookingfrontend/applications/document/{id}/download",
     *     summary="Download a document of an application",
     *     description="Only for whoever may view the application the document belongs to, as GET /bookingfrontend/applications/{id}.",
     *     tags={"Applications"},
     *     @OA\Parameter(name="id", in="path", description="ID of the document", required=true, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="secret", in="query", description="The application's secret, for access without a login", required=false, @OA\Schema(type="string")),
     *     @OA\Response(response=200, description="Document file"),
     *     @OA\Response(response=403, description="Unauthorized to view this document"),
     *     @OA\Response(response=404, description="Document, its application or its file not found")
     * )
     */
    public function downloadDocument(Request $request, Response $response, array $args): Response
    {
        try {
            $document = $this->documentService->getDocumentById((int)$args['id']);
            $application = $document ? $this->applicationService->getApplicationById((int)$document->owner_id) : null;
        } catch (Exception $e) {
            return ResponseHelper::sendErrorResponse(['error' => 'Error downloading document'], 500);
        }
        if (!$document) {
            return ResponseHelper::sendErrorResponse(['error' => 'Document not found'], 404);
        }
        if (!$application) {
            return ResponseHelper::sendErrorResponse(['error' => 'Associated application not found'], 404);
        }

        if (!$this->applicationHelper->canViewApplication($application, $request)) {
            return ResponseHelper::sendErrorResponse(['error' => 'Unauthorized to view this document'], 403);
        }

        return parent::downloadDocument($request, $response, $args);
    }


    /**
     * @OA\Post(
     *     path="/bookingfrontend/applications/{id}/documents",
     *     summary="Upload documents for an application",
     *     description="Upload one or more documents to an application. Only the application owner or delegates can upload documents.",
     *     tags={"Applications"},
     *     security={{ "oidc": {} }},
     *     @OA\Parameter(
     *         name="id",
     *         in="path",
     *         description="ID of the application",
     *         required=true,
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\MediaType(
     *             mediaType="multipart/form-data",
     *             @OA\Schema(
     *                 @OA\Property(
     *                     property="files[]",
     *                     type="array",
     *                     @OA\Items(type="string", format="binary"),
     *                     description="The files to upload"
     *                 )
     *             )
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Documents successfully uploaded",
     *         @OA\JsonContent(
     *             @OA\Property(property="message", type="string"),
     *             @OA\Property(
     *                 property="document_ids",
     *                 type="array",
     *                 @OA\Items(type="integer")
     *             )
     *         )
     *     ),
     *     @OA\Response(
     *         response=400,
     *         description="No files provided"
     *     ),
     *     @OA\Response(
     *         response=403,
     *         description="Unauthorized to upload documents to this application"
     *     ),
     *     @OA\Response(
     *         response=404,
     *         description="Application not found"
     *     ),
     *     @OA\Response(
     *         response=422,
     *         description="A file was refused (type, size or name); none of the files were stored",
     *         @OA\JsonContent(
     *             @OA\Property(property="error", type="string"),
     *             @OA\Property(property="errors", type="array", @OA\Items(type="string"))
     *         )
     *     )
     * )
     */
    public function uploadDocument(Request $request, Response $response, array $args): Response
    {
        try {
            $applicationId = (int)$args['id'];

            // Get application using ApplicationService
            $application = $this->applicationService->getApplicationById($applicationId);
            if (!$application) {
                return ResponseHelper::sendErrorResponse(
                    ['error' => 'Application not found'],
                    404
                );
            }

            // Verify ownership
            if (!$this->applicationHelper->canModifyApplication($application, $request)) {
                return ResponseHelper::sendErrorResponse(
                    ['error' => 'Unauthorized to upload documents to this application'],
                    403
                );
            }

            $uploadedFiles = $request->getUploadedFiles();

            if (empty($uploadedFiles['files'])) {
                return ResponseHelper::sendErrorResponse(
                    ['error' => 'No files uploaded'],
                    400
                );
            }
            $files = $uploadedFiles['files'];
            if (!is_array($files)) {
                $files = [$files];
            }

            $parseBody = $request->getParsedBody();

            // Every file is checked before any is stored; one refused file stores none.
            $result = $this->documentService->storeUploads($applicationId, $files, [
                'description' => $parseBody['description'] ?? null,
                'focal_point_x' => $parseBody['focal_point_x'] ?? null,
                'focal_point_y' => $parseBody['focal_point_y'] ?? null,
            ]);
            if (!empty($result['errors'])) {
                return ResponseHelper::sendErrorResponse(
                    ['error' => implode("\n", $result['errors']), 'errors' => $result['errors']],
                    422
                );
            }
            $documents = $result['ids'];

            WebSocketHelper::triggerPartialApplicationsUpdate();


            $response->getBody()->write(json_encode([
                'message' => 'Files uploaded successfully',
                'document_ids' => $documents
            ]));
            return $response->withHeader('Content-Type', 'application/json');

        } catch (\Throwable $e) {
            // The message, file and trace go to phpgw_log, not to the citizen.
            $log = new Log();
            $log->fatal([
                'text' => get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
            return ResponseHelper::sendErrorResponse(
                ['error' => lang('booking.attachment_upload_failed')],
                500
            );
        }
    }


    /**
     * @OA\Delete(
     *     path="/bookingfrontend/applications/document/{id}",
     *     summary="Delete a document from an application",
     *     description="Delete a specific document. Only the application owner or delegates can delete documents.",
     *     tags={"Applications"},
     *     security={{ "oidc": {} }},
     *     @OA\Parameter(
     *         name="id",
     *         in="path",
     *         description="ID of the document to delete",
     *         required=true,
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\Response(
     *         response=204,
     *         description="Document successfully deleted"
     *     ),
     *     @OA\Response(
     *         response=403,
     *         description="Unauthorized to delete this document"
     *     ),
     *     @OA\Response(
     *         response=404,
     *         description="Document or associated application not found"
     *     )
     * )
     */
    public function deleteDocument(Request $request, Response $response, array $args): Response
    {
        try {
            $documentId = (int)$args['id'];

            $document = $this->documentService->getDocumentById($documentId);
            if (!$document) {
                return ResponseHelper::sendErrorResponse(
                    ['error' => 'Document not found'],
                    404
                );
            }

            // Get the application using ApplicationService
            $application = $this->applicationService->getApplicationById($document->owner_id);
            if (!$application) {
                return ResponseHelper::sendErrorResponse(
                    ['error' => 'Associated application not found'],
                    404
                );
            }

            // Verify ownership
            if (!$this->applicationHelper->canModifyApplication($application, $request)) {
                return ResponseHelper::sendErrorResponse(
                    ['error' => 'Unauthorized to delete this document'],
                    403
                );
            }

            // Delete the document and its file
            $this->documentService->deleteDocument($documentId);
            WebSocketHelper::triggerPartialApplicationsUpdate();

            return $response->withStatus(204);

        } catch (Exception $e) {
            return ResponseHelper::sendErrorResponse(
                ['error' => "Error deleting document: " . $e->getMessage()],
                500
            );
        }
    }



    /**
     * @OA\Post(
     *     path="/bookingfrontend/applications/simple",
     *     summary="Create a simple application booking for a specific timeslot",
     *     tags={"Applications"},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             type="object",
     *             required={"resource_id", "building_id", "from", "to"},
     *             @OA\Property(property="resource_id", type="integer"),
     *             @OA\Property(property="building_id", type="integer"),
     *             @OA\Property(property="from", type="integer", description="Start timestamp in seconds"),
     *             @OA\Property(property="to", type="integer", description="End timestamp in seconds")
     *         )
     *     ),
     *     @OA\Response(
     *         response=201,
     *         description="Simple application created",
     *         @OA\JsonContent(
     *             type="object",
     *             @OA\Property(property="id", type="integer"),
     *             @OA\Property(property="message", type="string"),
     *             @OA\Property(property="status", type="string")
     *         )
     *     ),
     *     @OA\Response(
     *         response=400,
     *         description="Invalid input or timeslot unavailable"
     *     )
     * )
     */
    public function createSimpleApplication(Request $request, Response $response): Response
    {
        try {
            $startTime = microtime(true);
            $session = Sessions::getInstance();
            $session_id = $session->get_session_id();

            if (empty($session_id)) {
                return ResponseHelper::sendErrorResponse(
                    ['error' => 'No active session'],
                    400
                );
            }

            $data = json_decode($request->getBody()->getContents(), true);
            if (!$data) {
                return ResponseHelper::sendErrorResponse(
                    ['error' => 'Invalid JSON data'],
                    400
                );
            }

            // Validate required fields
            $requiredFields = ['resource_id', 'building_id', 'from', 'to'];
            foreach ($requiredFields as $field) {
                if (!isset($data[$field])) {
                    return ResponseHelper::sendErrorResponse(
                        ['error' => "Missing required field: {$field}"],
                        400
                    );
                }
            }

            // Optimized timestamp conversion - reduce object creation and string operations
            $fromTimestamp = is_numeric($data['from']) ? (int)$data['from'] : 0;
            $toTimestamp = is_numeric($data['to']) ? (int)$data['to'] : 0;

            // If these look like milliseconds (13 digits), convert to seconds
            if ($fromTimestamp > 10000000000) {
                $fromTimestamp = (int)($fromTimestamp / 1000);
            }
            if ($toTimestamp > 10000000000) {
                $toTimestamp = (int)($toTimestamp / 1000);
            }

            // Create DateTime objects with Oslo timezone once
            $osloTz = new \DateTimeZone('Europe/Oslo');
            $fromDate = new \DateTime('@' . $fromTimestamp); // Create with UTC
            $fromDate->setTimezone($osloTz);                 // Convert to Oslo

            $toDate = new \DateTime('@' . $toTimestamp);     // Create with UTC
            $toDate->setTimezone($osloTz);                   // Convert to Oslo

            // Format for database with Oslo timezone
            $from = $fromDate->format('Y-m-d H:i:s');
            $to = $toDate->format('Y-m-d H:i:s');


            // Generate unique request ID for Redis request-reply
            $requestId = bin2hex(random_bytes(16));

            // Get owner info for the booking
            $bouser = new UserHelper();
            $ownerId = $this->userSettings['account_id'] ?? 0;
            $ssn = $bouser->ssn ?? null;

            // Forward booking request to Node FIFO queue via Redis
            $bookingRequest = [
                'requestId' => $requestId,
                'resourceId' => (int)$data['resource_id'],
                'buildingId' => (int)$data['building_id'],
                'from' => $from,
                'to' => $to,
                'sessionId' => $session_id,
                'ownerId' => $ownerId,
                'ssn' => $ssn,
            ];

            RedisService::sendNotification($bookingRequest, 'booking_requests');

            $responseData = [
                'requestId' => $requestId,
                'status' => 'queued',
            ];

            $response->getBody()->write(json_encode($responseData));
            return $response->withStatus(202)
                ->withHeader('Content-Type', 'application/json');
        } catch (Exception $e) {
            return ResponseHelper::sendErrorResponse(
                ['error' => "Error queuing booking: " . $e->getMessage()],
                500
            );
        }
    }

    /**
     * Poll for the result of a queued simple booking request.
     * The Node WS server writes the result to Redis after processing.
     */
    public function getSimpleApplicationStatus(Request $request, Response $response, array $args): Response
    {
        $requestId = $args['requestId'] ?? null;
        if (!$requestId || !preg_match('/^[a-f0-9]{32}$/', $requestId)) {
            return ResponseHelper::sendErrorResponse(['error' => 'Invalid request ID'], 400);
        }

        try {
            $host = getenv('REDIS_HOST') ?: 'redis';
            $port = (int)(getenv('REDIS_PORT') ?: 6379);

            $redis = new \Predis\Client([
                'scheme' => 'tcp',
                'host' => $host,
                'port' => $port,
            ]);

            $result = $redis->get("booking_result:{$requestId}");

            if ($result === null) {
                $response->getBody()->write(json_encode([
                    'requestId' => $requestId,
                    'status' => 'pending',
                ]));
                return $response->withStatus(200)
                    ->withHeader('Content-Type', 'application/json');
            }

            $data = json_decode($result, true);
            $statusCode = ($data['error'] ?? false) ? 409 : 200;

            $response->getBody()->write($result);
            return $response->withStatus($statusCode)
                ->withHeader('Content-Type', 'application/json');
        } catch (Exception $e) {
            return ResponseHelper::sendErrorResponse(
                ['error' => 'Failed to check booking status: ' . $e->getMessage()],
                500
            );
        }
    }

    /**
     * @OA\Get(
     *     path="/bookingfrontend/applications/articles",
     *     summary="Get available articles for resources",
     *     tags={"Applications"},
     *     @OA\Parameter(
     *         name="resources[]",
     *         in="query",
     *         required=true,
     *         @OA\Schema(type="array", @OA\Items(type="integer"))
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="List of articles",
     *         @OA\JsonContent(
     *             type="array",
     *              @OA\Items(type="object")
     *         )
     *     )
     * )
     */
    public function getArticlesByResources(Request $request, Response $response): Response
    {
        try
        {
            $resources = $request->getQueryParams()['resources'] ?? [];

            if (empty($resources))
            {
                return ResponseHelper::sendErrorResponse(
                    ['error' => 'Resources parameter is required'],
                    400
                );
            }

            // Get articles by resources directly from the repository
            $articles = $this->articleRepository->getArticlesByResources($resources);

            $response->getBody()->write(json_encode($articles));
            return $response->withHeader('Content-Type', 'application/json');
        } catch (Exception $e)
        {
            return ResponseHelper::sendErrorResponse(
                ['error' => "Error fetching articles: " . $e->getMessage()],
                500
            );
        }
    }

    /**
     * Broadcasts a notification when a partial application is created
     *
     * @param int $id The ID of the created partial application
     * @param array $data The application data
     * @return void
     */
    protected function broadcastPartialApplicationCreated(int $id, array $data): void
    {
        try {
            // Extract relevant information to include in the notification
            $notificationData = [
                'id' => $id,
                'type' => 'partial_application_created',
                'resource_id' => $data['resources'][0] ?? null,
                'timestamp' => date('c')
            ];

            // Send the notification through WebSocket
            WebSocketHelper::sendNotification(
                'New partial application created',
                $notificationData
            );
        } catch (Exception $e) {
            // Log error but don't interrupt the main request flow
            error_log("WebSocket notification error: " . $e->getMessage());
        }
    }

    /**
     * Gets the affected timeslots for a resource in the same format as the get_freetime endpoint
     *
     * @param int $buildingId The building ID
     * @param int $resourceId The resource ID
     * @param \DateTime $startDate The start date for query
     * @param \DateTime $endDate The end date for query
     * @return array Timeslots in the same format as the get_freetime endpoint
     */
    protected function getAffectedTimeslots(int $buildingId, int $resourceId, \DateTime $startDate, \DateTime $endDate): array
    {
        $freeTimeService = new FreeTimeService();
        $timeslots = $freeTimeService->getFreeTime(
            $buildingId,
            $resourceId,
            $startDate->format('Y-m-d'),
            $endDate->format('Y-m-d'),
            true,  // detailed_overlap
            true   // stop_on_end_date
        );
        return isset($timeslots[$resourceId]) ? $timeslots[$resourceId] : [];
    }

    /**
     * Sends WebSocket notifications to entity rooms when timeslot reservation changes
     * Notifies both the building and resource rooms about the changed overlap status
     *
     * @param int $buildingId The building ID
     * @param int $resourceId The resource ID
     * @param string $from Start datetime
     * @param string $to End datetime
     * @param int $applicationId Application ID that caused the change
     * @return void
     */
    protected function notifyTimeslotChanged(int $buildingId, int $resourceId, string $from, string $to, int $applicationId): void
    {
        try {
            // Always use Oslo timezone
            $tzObject = new \DateTimeZone('Europe/Oslo');

            // Create DateTime objects with the Oslo timezone
            $startDateTime = new \DateTime($from, $tzObject);
            $endDateTime = new \DateTime($to, $tzObject);

            // Dates for fetching overlapped timeslots
            $queryStartDate = clone $startDateTime;
            $queryStartDate->modify('-1 day')->setTime(0, 0, 0); // Start one day before

            $queryEndDate = clone $endDateTime;
            $queryEndDate->modify('+1 day')->setTime(23, 59, 59); // End one day after

            // Get the affected timeslots from the booking engine after the change
            // This uses the same logic as the get_freetime endpoint
            $affectedTimeslots = [];
            $resourceTimeslots = $this->getAffectedTimeslots($buildingId, $resourceId, $queryStartDate, $queryEndDate);
            if (!empty($resourceTimeslots)) {
                $affectedTimeslots[$resourceId] = $resourceTimeslots;
            }

            // Prepare detailed data for both notifications
            $eventData = [
                'application_id' => $applicationId,
                'from' => $from,
                'to' => $to,
                'change_type' => 'overlap_status',
                'affected_timeslots' => $affectedTimeslots
            ];

            // Notify the building room - this will only go to clients subscribed to this entity
            WebSocketHelper::sendEntityNotification(
                'building',
                $buildingId,
                'Timeslot reservation changed',
                'updated',
                $eventData
            );

            // Prepare resource-specific data (include resource ID)
            $resourceData = $eventData;
            $resourceData['resource_id'] = $resourceId;

            // For resource-specific notifications, use a simplified format
            if (isset($affectedTimeslots[$resourceId])) {
                $resourceData['affected_timeslots'] = $affectedTimeslots[$resourceId];
            } else {
                $resourceData['affected_timeslots'] = [];
            }

            // Notify the resource room - this will only go to clients subscribed to this entity
            WebSocketHelper::sendEntityNotification(
                'resource',
                $resourceId,
                'Timeslot reservation changed',
                'updated',
                $resourceData
            );

            error_log("WebSocket notifications sent for timeslot reservation: building_id={$buildingId}, resource_id={$resourceId}, from={$from}, to={$to}");
        } catch (Exception $e) {
            // Log error but don't interrupt the main request flow
            error_log("WebSocket notification error: " . $e->getMessage());
        }
    }

    /**
     * Convert a deadline value + unit pair to seconds.
     * Returns 0 if no deadline is configured.
     */
    public static function deadlineToSeconds(?int $value, ?string $unit): int
    {
        if (!$value || !$unit) {
            return 0;
        }
        switch ($unit) {
            case 'hours':
                return $value * 3600;
            case 'days':
                return $value * 86400;
            case 'weeks':
                return $value * 604800;
            default:
                return 0;
        }
    }
}
