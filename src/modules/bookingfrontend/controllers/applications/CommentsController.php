<?php

namespace App\modules\bookingfrontend\controllers\applications;

use App\modules\bookingfrontend\helpers\ApplicationHelper;
use App\helpers\ResponseHelper;
use App\modules\bookingfrontend\services\applications\ApplicationCommentsService;
use App\modules\bookingfrontend\services\applications\ApplicationService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Exception;

class CommentsController
{
    private ApplicationCommentsService $commentsService;
    private ApplicationService $applicationService;
    private ApplicationHelper $applicationHelper;

    public function __construct()
    {
        $this->commentsService = new ApplicationCommentsService();
        $this->applicationService = new ApplicationService();
        $this->applicationHelper = new ApplicationHelper();
    }

    /**
     * Get comments for an application
     * GET /api/applications/{id}/comments
     */
    public function getApplicationComments(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        try {
            $applicationId = (int) $args['id'];
            
            // Verify application exists and user has access
            $application = $this->applicationService->getApplicationById($applicationId);
            if (!$application) {
                return ResponseHelper::sendErrorResponse([
                    'error' => 'Application not found'
                ], 404, $response);
            }

            // Check if user can access this application
            if (!$this->applicationHelper->canViewApplication($application, $request)) {
                return ResponseHelper::sendErrorResponse([
                    'error' => 'Unauthorized to view this application'
                ], 403, $response);
            }

            // Get query parameters
            $queryParams = $request->getQueryParams();
            $types = isset($queryParams['types']) ? explode(',', $queryParams['types']) : ['comment'];
            
            // Get comments
            $comments = $this->commentsService->getApplicationComments($applicationId, $types);
            
            // Get comment statistics
            $stats = $this->commentsService->getCommentStats($applicationId);

            return ResponseHelper::sendJSONResponse([
                'comments' => $comments,
                'stats' => $stats
            ], 200, $response);

        } catch (Exception $e) {
            error_log("Error getting application comments: " . $e->getMessage());
            return ResponseHelper::sendErrorResponse([
                'error' => 'Failed to retrieve comments'
            ], 500, $response);
        }
    }

    /**
     * Add a comment to an application
     * POST /api/applications/{id}/comments
     */
    public function addApplicationComment(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        try {
            $applicationId = (int) $args['id'];
            
            // Verify application exists and user has access
            $application = $this->applicationService->getApplicationById($applicationId);
            if (!$application) {
                return ResponseHelper::sendErrorResponse([
                    'error' => 'Application not found'
                ], 404, $response);
            }

            // Check if user can add comments to this application
            if (!$this->applicationHelper->canAddComments($application, $request)) {
                return ResponseHelper::sendErrorResponse([
                    'error' => 'Unauthorized to add comments to this application'
                ], 403, $response);
            }

            // Get request body
            $body = $request->getBody()->getContents();
            $data = json_decode($body, true);
            
            if (!$data) {
                return ResponseHelper::sendErrorResponse([
                    'error' => 'Invalid JSON data'
                ], 400, $response);
            }
            
            if (!isset($data['comment']) || empty(trim($data['comment']))) {
                return ResponseHelper::sendErrorResponse([
                    'error' => 'Comment text is required'
                ], 400, $response);
            }

            // Validate comment text
            $comment = trim($data['comment']);
            if (strlen($comment) === 0) {
                return ResponseHelper::sendErrorResponse([
                    'error' => 'Comment cannot be empty'
                ], 400, $response);
            }

            if (strlen($comment) > 10000) {
                return ResponseHelper::sendErrorResponse([
                    'error' => 'Comment is too long (maximum 10000 characters)'
                ], 400, $response);
            }

            // Get comment type (default to 'comment')
            $type = isset($data['type']) && in_array($data['type'], ['comment', 'ownership']) 
                ? $data['type'] 
                : 'comment';

            // Optional: the element of this application the comment is about (GH #1392).
            // The service refuses an element of another application.
            $element = null;
            if (isset($data['element_type']) || isset($data['element_id'])) {
                $element = ['type' => $data['element_type'] ?? null, 'id' => $data['element_id'] ?? null];
            }

            // Add the comment. A secret-link caller has no session, so the service
            // cannot name them; the controller is the only layer that knows how this
            // request was authorised.
            $author = $this->applicationHelper->resolveCommentAuthor($application, $request);
            $createdComment = $this->commentsService->addComment($applicationId, $comment, $type, $author, null, $element);

            return ResponseHelper::sendJSONResponse([
                'comment' => $createdComment,
                'message' => 'Comment added successfully'
            ], 201, $response);

        } catch (\InvalidArgumentException $e) {
            return ResponseHelper::sendErrorResponse([
                'error' => $e->getMessage()
            ], 400, $response);
        } catch (Exception $e) {
            error_log("Error adding application comment: " . $e->getMessage());
            return ResponseHelper::sendErrorResponse([
                'error' => 'Failed to add comment'
            ], 500, $response);
        }
    }

    /**
     * Update application status with comment
     * PUT /api/applications/{id}/status
     */
    /**
     * Returns an error message if the application may not be cancelled/withdrawn
     * (booking already started, or resource cancellation deadline passed), otherwise null.
     */
    private function getCancellationBlockedError(int $applicationId): ?string
    {
        $dates = $this->applicationService->applicationRepository->fetchDates($applicationId);
        $resources = $this->applicationService->applicationRepository->fetchResources($applicationId);

        if (empty($dates)) {
            return null;
        }

        $tz = new \DateTimeZone('Europe/Oslo');
        $earliestFrom = null;
        foreach ($dates as $date) {
            $from = new \DateTime($date['from_'], $tz);
            if ($earliestFrom === null || $from < $earliestFrom) {
                $earliestFrom = $from;
            }
        }

        $now = new \DateTime('now', $tz);
        if ($earliestFrom && $now >= $earliestFrom) {
            return 'The booking has already started';
        }

        foreach ($resources as $resource) {
            $deadlineSeconds = ApplicationController::deadlineToSeconds(
                $resource['cancellation_deadline_value'] ?? null,
                $resource['cancellation_deadline_unit'] ?? null
            );
            if ($deadlineSeconds > 0) {
                $cutoff = (clone $earliestFrom)->modify("-{$deadlineSeconds} seconds");
                if ($now > $cutoff) {
                    return 'Cancellation deadline has passed for this booking';
                }
            }
        }

        return null;
    }

    public function updateApplicationStatus(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        try {
            $applicationId = (int) $args['id'];
            
            // Verify application exists and user has access
            $application = $this->applicationService->getApplicationById($applicationId);
            if (!$application) {
                return ResponseHelper::sendErrorResponse([
                    'error' => 'Application not found'
                ], 404, $response);
            }

            // Check if user can update status of this application
            if (!$this->applicationHelper->canUpdateStatus($application, $request)) {
                return ResponseHelper::sendErrorResponse([
                    'error' => 'Unauthorized to update status of this application'
                ], 403, $response);
            }

            // Get request body
            $data = json_decode($request->getBody()->getContents(), true);
            
            if (!$data || empty($data['status'])) {
                return ResponseHelper::sendErrorResponse([
                    'error' => 'Status is required'
                ], 400, $response);
            }

            // An applicant may only WITHDRAW. Every caller canUpdateStatus lets in is an applicant (the
            // emailed secret link, the cart's own session, a logged-in owner): accepting, rejecting or
            // re-opening an application is the case officer's, through the booking module, and the
            // checkout sets NEW/ACCEPTED/REJECTED itself. Any other value is refused 403 (the caller may
            // see the application but may not make that change; not 400, because resending a corrected
            // body would not help) here, BEFORE the comment, the status, the notifications and the
            // schedule deactivation below, so a refused request leaves no trace.
            $newStatus = strtoupper($data['status']);

            if ($newStatus !== 'CANCELLED') {
                return ResponseHelper::sendErrorResponse([
                    'error' => 'An applicant may only withdraw an application (status CANCELLED)'
                ], 403, $response);
            }

            // When withdrawing/cancelling, the booking must not have started and the
            // resource cancellation deadline must not have passed.
            if ($newStatus === 'CANCELLED') {
                $blockedError = $this->getCancellationBlockedError($applicationId);
                if ($blockedError !== null) {
                    return ResponseHelper::sendErrorResponse(['error' => $blockedError], 409, $response);
                }
            }

            // Get optional additional comment
            $additionalComment = isset($data['comment']) ? trim($data['comment']) : null;
            if ($additionalComment && strlen($additionalComment) > 10000) {
                return ResponseHelper::sendErrorResponse([
                    'error' => 'Comment is too long (maximum 10000 characters)'
                ], 400, $response);
            }

            // Update status and add comments. Same reasoning as addApplicationComment:
            // a citizen cancelling from their emailed link has no session to be named by.
            $author = $this->applicationHelper->resolveCommentAuthor($application, $request);
            $createdComments = $this->commentsService->addStatusChangeComment(
                $applicationId,
                $newStatus,
                $additionalComment,
                $author
            );

            // When cancelling, deactivate any linked schedule entities (events/allocations/
            // bookings) so they no longer occupy the calendar.
            if ($newStatus === 'CANCELLED') {
                $this->applicationService->applicationRepository->deactivateAssociatedEntities($applicationId);
            }

            return ResponseHelper::sendJSONResponse([
                'comments' => $createdComments,
                'status' => $newStatus,
                'message' => 'Application status updated successfully'
            ], 200, $response);

        } catch (Exception $e) {
            error_log("Error updating application status: " . $e->getMessage());
            return ResponseHelper::sendErrorResponse([
                'error' => 'Failed to update application status'
            ], 500, $response);
        }
    }


    /**
     * Get comment statistics for an application
     * GET /api/applications/{id}/comments/stats
     */
    public function getApplicationCommentStats(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        try {
            $applicationId = (int) $args['id'];
            
            // Verify application exists and user has access
            $application = $this->applicationService->getApplicationById($applicationId);
            if (!$application) {
                return ResponseHelper::sendErrorResponse([
                    'error' => 'Application not found'
                ], 404, $response);
            }

            // Check if user can access this application
            if (!$this->applicationHelper->canViewApplication($application, $request)) {
                return ResponseHelper::sendErrorResponse([
                    'error' => 'Unauthorized to view this application'
                ], 403, $response);
            }

            // Get comment statistics
            $stats = $this->commentsService->getCommentStats($applicationId);

            return ResponseHelper::sendJSONResponse($stats, 200, $response);

        } catch (Exception $e) {
            error_log("Error getting application comment stats: " . $e->getMessage());
            return ResponseHelper::sendErrorResponse([
                'error' => 'Failed to retrieve comment statistics'
            ], 500, $response);
        }
    }
}