<?php

namespace App\modules\bookingfrontend\services\applications;

use App\modules\bookingfrontend\helpers\ApplicationDeactivatedException;
use App\modules\bookingfrontend\helpers\ApplicationDeactivation;
use App\modules\bookingfrontend\helpers\NotInCartException;
use App\modules\bookingfrontend\helpers\ParentApplicationChoiceException;
use App\modules\bookingfrontend\helpers\PriceSetException;
use App\modules\bookingfrontend\helpers\UserHelper;
use App\modules\bookingfrontend\helpers\WebSocketHelper;
use App\modules\bookingfrontend\models\Application;
use App\modules\booking\models\Document;
use App\modules\bookingfrontend\repositories\ApplicationRepository;
use App\modules\bookingfrontend\repositories\ArticleRepository;
use App\modules\booking\repositories\HospitalityOrderRepository;
use App\Database\Db;
use App\modules\booking\services\DocumentService;
use App\modules\bookingfrontend\services\EventService;
use App\modules\booking\services\EmailService;
use App\modules\bookingfrontend\services\TestEmailService;
use App\modules\phpgwapi\services\Settings;
use PDO;
use Exception;

require_once SRC_ROOT_PATH . '/helpers/LegacyObjectHandler.php';


class ApplicationService
{
    private $db;
    private $documentService;
    private $emailService;
    private $userHelper;
    private $userSettings;
    public $applicationRepository; // Made public to access from controller
    private $articleRepository;

    public function __construct()
    {
        $this->db = Db::getInstance();
        $this->documentService = new DocumentService(Document::OWNER_APPLICATION);
        $this->emailService = new EmailService();
        $this->userHelper = new UserHelper();
        $this->userSettings = Settings::getInstance()->get('user');
        $this->articleRepository = new ArticleRepository();
        $this->applicationRepository = new ApplicationRepository();
    }

    /**
     * Get partial applications for a session
     *
     * @param string $session_id Session ID
     * @return array Array of applications
     */
    public function getPartialApplications(string $session_id): array
    {
        return $this->applicationRepository->getPartialApplications($session_id);
    }

    /**
     * Stops a submit while the cart holds a line whose price the applicant has not seen
     * (ref #1477). With the price category hidden, a time slot booked while it was shown
     * waits at 0 kr with no price, and checkout shows no amount for it. Such a line is
     * priced here as the submit would price it, and stored at once; the submit stops with
     * nothing submitted, so the applicant sees the amount and submits again, and that
     * submit finds nothing to price. While the category is shown nothing is read or
     * written: such a line is refused inside the submit (assertPriceChoicesMade, 422).
     *
     * Call it before the submit opens a transaction: rolled back, the price would be lost
     * and every submit stopped again.
     *
     * @param string $session_id Session ID
     * @throws PriceSetException When a line was given a price
     */
    public function stopIfPriceSetBeforeSubmit(string $session_id): void
    {
        if (!$this->articleRepository->hidesPriceChoice()) {
            return;
        }

        if ($this->db->inTransaction()) {
            throw new \LogicException('The price set before submit must be stored outside the submit\'s transaction');
        }

        $applicationIds = array_column($this->getPartialApplications($session_id), 'id');
        $priced = $this->articleRepository->priceLinesPendingWhileHidden($applicationIds);
        if (empty($priced)) {
            return;
        }

        // Every open view of the cart shows the amount, not only the one that submitted
        WebSocketHelper::triggerPartialApplicationsUpdate($session_id);

        throw new PriceSetException(array_unique($priced));
    }

    /**
     * Get applications by SSN
     *
     * @param string $ssn Social security number
     * @param bool $includeOrganizations Whether to include organization applications
     * @return array Array of applications
     */
    public function getApplicationsBySsn(string $ssn, bool $includeOrganizations = false): array
    {
        return $this->applicationRepository->getApplicationsBySsnAndOrganizations($ssn, $includeOrganizations);
    }

    /**
     * Get an application by ID
     *
     * @param int $id Application ID
     * @return array|null The application data or null if not found
     */
    public function getApplicationById(int $id): ?array
    {
        return $this->applicationRepository->getApplicationById($id);
    }

    /**
     * Get a full application object with all related data
     *
     * @param int $id Application ID
     * @return Application|null The complete application data or null if not found
     */
    public function getFullApplication(int $id): ?Application
    {
        return $this->applicationRepository->getFullApplication($id);
    }

    /**
     * Calculate total sum of applications (article orders + hospitality orders where included in checkout).
     *
     * @param array $applications Array of applications
     * @return float Total sum
     */
    public function calculateTotalSum(array $applications): float
    {
        $total_sum = 0;
        foreach ($applications as $application)
        {
            foreach ($application['orders'] as $order)
            {
                $total_sum += $order['sum'];
            }
        }

        // Add hospitality order totals where include_in_checkout_payment is enabled
        $applicationIds = array_column($applications, 'id');
        if (!empty($applicationIds)) {
            $hospitalityOrderRepo = new HospitalityOrderRepository();
            $total_sum += $hospitalityOrderRepo->getCheckoutTotal($applicationIds);
        }

        return round($total_sum, 2);
    }

    /**
     * Delete a partial application
     *
     * @param int $id The application ID
     * @return bool True if deleted successfully
     * @throws Exception If deletion fails
     */
    public function deletePartial(int $id): bool
    {
        return $this->applicationRepository->deletePartial($id);
    }

    /**
     * Save a new partial application or update an existing one
     *
     * @param array $data Application data
     * @return int The application ID
     */
    public function savePartialApplication(array $data): int
    {
        // «Deaktiver søknad»: the resources an application is made for are checked here, for a create (POST) and an
        // update (PUT) alike, under the building the payload names, which is the one the application is stored under
        // (ref #1567). It only reads, so it runs before the transaction below and writes nothing when it refuses.
        if (isset($data['resources']))
        {
            $this->assertApplicationAllowed($data['resources'], $data['building_id'] ?? null);
        }

        if (empty($data['id']))
        {
            return $this->applicationRepository->savePartialApplication($data);
        }

        // An update replaces what an application holds: only while it is in the cart (operator ruling 2026-11-25),
        // decided on the locked row inside the transaction that writes. The repository joins an open transaction and
        // commits nothing of its own then.
        $this->db->beginTransaction();
        try
        {
            $this->assertInCart((int)$data['id']);
            $id = $this->applicationRepository->savePartialApplication($data);
            $this->db->commit();

            return $id;
        } catch (\Throwable $e)
        {
            if ($this->db->inTransaction())
            {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Lock the application's row and refuse unless it is in the cart (stored status NEWPARTIAL1). Call it as the first
     * statement of the transaction that writes: a checkout that is changing the status waits for that transaction, and a
     * status already changed is seen here, so the check and the writes cannot be separated by a checkout.
     *
     * @throws NotInCartException
     */
    private function assertInCart(int $id): void
    {
        if (!$this->applicationRepository->lockApplicationInCart($id))
        {
            throw new NotInCartException();
        }
    }

    /**
     * An application may be made for a resource only when «Deaktiver søknad» is set neither on the resource nor on
     * the building the application is booked under, and that building holds the resource (ref #1567). The one place
     * the booking frontend's create paths ask.
     *
     * @param mixed $resources Resource ids, or rows with an `id`
     * @param mixed $buildingId The building the application is booked under; none (null, 0, no id): ANY building
     *                          that holds a resource having the flag refuses it
     * @throws ApplicationDeactivatedException When any of them is refused; nothing has been written
     */
    public function assertApplicationAllowed($resources, $buildingId = null): void
    {
        (new ApplicationDeactivation($this->db))->assertAllowed($resources, $buildingId);
    }

    /**
     * A cart may be submitted only when none of its applications holds a resource «Deaktiver søknad» refuses under
     * the building THAT application is booked under (ref #1567). It only reads, so a controller calls it before
     * anything that writes (stopIfPriceSetBeforeSubmit stores a price): a refusal then makes no write at all.
     *
     * @throws ApplicationDeactivatedException When a resource of the cart is refused; nothing has been written
     */
    public function assertCartAllowed(string $session_id): void
    {
        (new ApplicationDeactivation($this->db))->assertAllowedIn($this->getPartialApplications($session_id));
    }

    /**
     * Patch an existing application with partial data
     *
     * @param array $data Partial application data
     * @throws Exception If update fails
     */
    public function patchApplication(array $data): void
    {
        // A patch that replaces the resources is a create path for them too (ref #1567). A patch cannot change the
        // building, so the resources are judged under the building the application is STORED under, never under a
        // building_id the payload happens to carry.
        if (isset($data['resources']))
        {
            $stored = $this->applicationRepository->getApplicationById((int)($data['id'] ?? 0));
            $this->assertApplicationAllowed($data['resources'], $stored['building_id'] ?? null);
        }

        try
        {
            $this->db->beginTransaction();

            // Only an application in the cart is changed (operator ruling 2026-11-25), decided on the locked row
            $this->assertInCart((int)$data['id']);

            // Handle main application data
            $this->applicationRepository->patchApplicationMainData($data);

            // Handle resources if present (complete replacement)
            if (isset($data['resources']))
            {
                $this->applicationRepository->saveApplicationResources($data['id'], $data['resources']);
            }

            // Handle dates if present (update existing, create new)
            if (isset($data['dates']))
            {
                $this->applicationRepository->patchApplicationDates($data['id'], $data['dates']);
            }

            // Handle articles if present (complete replacement)
            if (isset($data['articles']))
            {
                $this->articleRepository->saveArticlesForApplication($data['id'], $data['articles']);
            }
            elseif (isset($data['resources']))
            {
                // The resources changed and no articles were sent: the stored lines of the resources
                // that left the application (and the add-ons only they offered) must not stay billed
                $this->articleRepository->pruneLinesOfRemovedResources($data['id']);
            }

            // Handle agegroups if present
            if (isset($data['agegroups']))
            {
                // Transform agegroups from agegroup_id format to match saveApplicationAgeGroups
                $transformedAgegroups = array_map(function ($ag)
                {
                    return [
                        'agegroup_id' => $ag['agegroup_id'],
                        'male' => $ag['male'],
                        'female' => $ag['female'] ?? 0
                    ];
                }, $data['agegroups']);

                $this->applicationRepository->saveApplicationAgeGroups($data['id'], $transformedAgegroups);
            }

            $this->db->commit();
        } catch (Exception $e)
        {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Apply updates to main application data
     *
     * @param array $data The data to update
     * @param int|null $id Optional ID parameter. If not provided, uses ID from data array
     */
    public function patchApplicationMainData(array $data, ?int $id = null): void
    {
        $this->applicationRepository->patchApplicationMainData($data, $id);
    }

    /**
     * Update applications with contact info and validate booking limits
     *
     * @param string $session_id Current session ID
     * @param array $data Contact and organization information
     * @param bool $finalize Whether to finalize applications (remove session_id) or keep them partial
     * @return array Updated applications with contact info
     * @throws Exception If update fails
     */
    public function updateApplicationsWithContactInfo(string $session_id, array $data, bool $finalize = true): array
    {
        $errors = $this->validateCheckoutData($data);
        if (!empty($errors))
        {
            throw new Exception(implode(", ", $errors));
        }

        $startedTransaction = false;
        try
        {
            // Only start transaction if not already in one
            if (!$this->db->inTransaction()) {
                $this->db->beginTransaction();
                $startedTransaction = true;
            }

            $applications = $this->getPartialApplications($session_id);

            if (empty($applications))
            {
                throw new Exception('No partial applications found for checkout');
            }

            // «Deaktiver søknad» may have been set after the cart was made: the resources in it are checked again
            // before anything is changed, each under the building its application is booked under, and a cart that
            // holds a refused resource is refused as a whole (ref #1567). The controllers have asked once already,
            // through assertCartAllowed(), before the price is stored; this is the check inside the transaction.
            (new ApplicationDeactivation($this->db))->assertAllowedIn($applications);

            // A timeslot booking leaves the resource unpriced until the citizen
            // has chosen a price; it must not be submitted as free. With the price
            // category hidden it is priced here instead, so the applications are read
            // again to carry that price
            if ($this->articleRepository->settlePendingPriceChoices(array_column($applications, 'id')) > 0)
            {
                $applications = $this->getPartialApplications($session_id);
            }

            $resourceBookings = [];
            foreach ($applications as $application)
            {
                foreach ($application['resources'] as $resource)
                {
                    $resourceId = $resource['id'];
                    if (!isset($resourceBookings[$resourceId]))
                    {
                        $resourceBookings[$resourceId] = 0;
                    }
                    $resourceBookings[$resourceId]++;
                }
            }

            // Check booking limits for all resources
            $ssn = $this->userHelper->ssn;

            if ($ssn)
            {
                foreach ($resourceBookings as $resourceId => $count)
                {
                    // Get resource details
                    $sql = "SELECT r.name, r.booking_limit_number, r.booking_limit_number_horizont
                        FROM bb_resource r
                        WHERE r.id = :id";
                    $stmt = $this->db->prepare($sql);
                    $stmt->bindParam(':id', $resourceId, \PDO::PARAM_INT);
                    $stmt->execute();
                    $resource = $stmt->fetch(\PDO::FETCH_ASSOC);

                    if ($resource && $resource['booking_limit_number'] > 0 && $resource['booking_limit_number_horizont'] > 0)
                    {
                        // Get existing bookings count
                        $existingCount = $this->getUserBookingCount($resourceId, $ssn, $resource['booking_limit_number_horizont']);

                        // Calculate total bookings after checkout
                        $totalBookings = $existingCount + $count;

                        // Check if limit would be exceeded
                        if ($totalBookings > $resource['booking_limit_number'])
                        {
                            throw new Exception(
                                "Quantity limit exceeded for {$resource['name']}: You already have {$existingCount} " .
                                "bookings and are trying to add {$count} more, which would exceed the maximum " .
                                "of {$resource['booking_limit_number']} bookings within {$resource['booking_limit_number_horizont']} days"
                            );
                        }
                    }
                }
            }

            // Handle parent_id selection per building
            $buildingParentIds = $data['building_parent_ids'] ?? [];

            // If legacy parent_id is provided, convert to new format
            if (isset($data['parent_id']) && empty($buildingParentIds)) {
                // Find the building of the legacy parent_id and use it
                $legacyParentId = self::applicationIdOrNull($data['parent_id']);
                foreach ($applications as $app) {
                    if ($legacyParentId !== null && (int)$app['id'] === $legacyParentId && empty($app['recurring_info'])) {
                        $buildingParentIds[$app['building_id']] = $legacyParentId;
                        break;
                    }
                }
            }

            // Generate fallback parent_ids per building if not provided
            if (empty($buildingParentIds)) {
                foreach ($applications as $app) {
                    if (empty($app['recurring_info'])) {
                        if (!isset($buildingParentIds[$app['building_id']])) {
                            $buildingParentIds[$app['building_id']] = $app['id'];
                        }
                    }
                }
            }

            // Validate parent_id building constraint if finalize is true
            if ($finalize && !empty($buildingParentIds)) {
                $this->validateBuildingParentIdConstraints($applications, $buildingParentIds);
            }

            // Prepare base update data
            $baseUpdateData = [
                'contact_name' => $data['contactName'],
                'contact_email' => $data['contactEmail'],
                'contact_phone' => $data['contactPhone'],
                'responsible_street' => $data['street'],
                'responsible_zip_code' => $data['zipCode'],
                'responsible_city' => $data['city'],
//                'name' => $data['eventTitle'],
                'organizer' => $data['organizerName'],
                'modified' => date('Y-m-d H:i:s')
            ];

            // Prepare customer data for checkout
            $baseUpdateData['customer_identifier_type'] = $data['customerType'];
            $baseUpdateData['customer_organization_number'] = $data['customerType'] === 'organization_number' ? $data['organizationNumber'] : null;
            $baseUpdateData['customer_organization_name'] = $data['customerType'] === 'organization_number' ? $data['organizationName'] : null;
            // Always store the applicant's own SSN, even for organization applications,
            // so we keep a reference to who created/owns the application.
            $baseUpdateData['customer_ssn'] = $this->userHelper->ssn;

            // Handle organization ID
            if ($data['customerType'] === 'organization_number') {
                if (!empty($data['organizationId'])) {
                    // Use organization ID provided by client
                    $baseUpdateData['customer_organization_id'] = (int)$data['organizationId'];
                } elseif (!empty($data['organizationNumber'])) {
                    // Look up organization ID and name by number
                    $sql = "SELECT id, name FROM bb_organization WHERE organization_number = :org_number";
                    $stmt = $this->db->prepare($sql);
                    $stmt->bindParam(':org_number', $data['organizationNumber'], \PDO::PARAM_STR);
                    $stmt->execute();
                    $organization = $stmt->fetch(\PDO::FETCH_ASSOC);

                    if ($organization) {
                        $baseUpdateData['customer_organization_id'] = (int)$organization['id'];
                        $baseUpdateData['customer_organization_name'] = $organization['name']; // Use DB name, not client name
                    } else {
                        // Organization not found - try to create it using modern OrganizationService
                        try {
                            $organizationService = new \App\modules\bookingfrontend\services\OrganizationService();
                            $organizationData = [
                                'organization_number' => $data['organizationNumber'],
                                'name' => $data['organizationName'],
                                'customer_identifier_type' => 'organization_number',
                                'customer_organization_number' => $data['organizationNumber'],
                                'customer_ssn' => $this->userHelper->ssn,
                                'contacts' => [
                                    [
                                        'name' => $data['contactName'],
                                        'email' => $data['contactEmail'],
                                        'phone' => $data['contactPhone']
                                    ]
                                ]
                            ];

                            $organizationId = $organizationService->createOrganization($organizationData);

                            if ($organizationId) {
                                $baseUpdateData['customer_organization_id'] = (int)$organizationId;
                                // Use the name as validated/processed by OrganizationService
                                // Note: OrganizationService appends " [ikke validert]" to the name
                            }
                        } catch (Exception $e) {
                            // Log the error but continue without organization ID
                            error_log("Failed to create organization for number {$data['organizationNumber']}: " . $e->getMessage());
                        }
                    }
                }
            }

            // Only set session_id to null if finalizing applications
            if ($finalize) {
                $baseUpdateData['session_id'] = null;
            }

            $updatedApplications = [];

            foreach ($applications as $application)
            {
                // For recurring applications that already have organization data, preserve it
                $updateData = $baseUpdateData;
                // For recurring applications, preserve organization data if it was set during creation
                if (!empty($application['recurring_info']) &&
                    isset($application['customer_identifier_type']) &&
                    $application['customer_identifier_type'] === 'organization_number') {

                    // Preserve existing organization data for recurring applications: the four organization fields.
                    // customer_ssn is NOT one of them: it is the personal number of whoever is checking out, set above
                    // from the session (NULL when anonymous) on every line, this one too, so what is stored there is
                    // never a value an earlier request put on the line (operator ruling 2026-11-25).
                    unset($updateData['customer_identifier_type']);
                    unset($updateData['customer_organization_number']);
                    unset($updateData['customer_organization_name']);
                    unset($updateData['customer_organization_id']);

                    error_log("RECURRING APP DEBUG: Preserving org data for app {$application['id']}, removed the organization fields from update data (customer_ssn is stamped from the session)");
                    error_log("RECURRING APP DEBUG: updateData keys after unset: " . implode(', ', array_keys($updateData)));
                } else {
                    error_log("RECURRING APP DEBUG: App {$application['id']} - recurring_info: " . (!empty($application['recurring_info']) ? 'yes' : 'no') .
                             ", customer_identifier_type: " . ($application['customer_identifier_type'] ?? 'null') .
                             ", customer_organization_id: " . ($application['customer_organization_id'] ?? 'null'));
                }

                $this->patchApplicationMainData($updateData, $application['id']);

                $updateData['session_id'] = $application['session_id']; // Keep session_id for partial applications

                $updatedApplications[] = array_merge($application, $updateData);
            }

            // Only commit if we started the transaction
            if ($startedTransaction) {
                $this->db->commit();
            }

            return $updatedApplications;

        } catch (Exception $e)
        {
            // Only rollback if we started the transaction
            if ($startedTransaction && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Complete application approval after successful Vipps payment
     * This is the modern equivalent of vipps_helper->approve_application()
     *
     * @param string $remote_order_id Payment order ID from Vipps
     * @param float $amount Payment amount
     * @return array Approved applications
     * @throws Exception If approval fails
     */
    public function approveVippsPayment(string $remote_order_id, float $amount): array
    {
        try {
            $this->db->beginTransaction();

            // Get application IDs from payment order using legacy system
            $soapplication = CreateObject('booking.soapplication');
            $application_ids = $soapplication->get_application_from_payment_order($remote_order_id);

            if (empty($application_ids)) {
                throw new Exception('No applications found for payment order: ' . $remote_order_id);
            }

            $approvedApplications = [];

            // Process each application in the payment
            foreach ($application_ids as $application_id) {
                // Get application details
                $application = $this->getApplicationById($application_id);
                if (!$application) {
                    throw new Exception('Application not found: ' . $application_id);
                }

                // Update application status to ACCEPTED
                $updateData = [
                    'status' => 'ACCEPTED',
                    'session_id' => null, // Finalize application
                    'modified' => date('Y-m-d H:i:s')
                ];

                $this->patchApplicationMainData($updateData, $application_id);

                // Create events for each timeslot (this already exists and works)
                $this->createEventForApplication($application_id);

                // Cancel blocks for this session to free up resources
                $this->cancelBlocksForApplication($application_id);

                $approvedApplications[] = array_merge($application, $updateData);
            }

            // Group applications by parent_id for email notifications
            $this->sendGroupedApplicationNotifications($approvedApplications);

            // Update payment status to completed (once for all applications)
            $soapplication->update_payment_status($remote_order_id, 'completed', 'CAPTURE');

            $this->db->commit();

            return $approvedApplications;

        } catch (Exception $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Handle failed or cancelled Vipps payment
     * Clean up applications and payment records
     *
     * @param string $remote_order_id Payment order ID from Vipps
     * @param string $operation Vipps operation (CANCEL, VOID, etc.)
     * @return bool Success status
     * @throws Exception If cleanup fails
     */
    public function cancelVippsPayment(string $remote_order_id, string $operation): bool
    {
        try {
            $this->db->beginTransaction();

            $soapplication = CreateObject('booking.soapplication');
            $sopurchase_order = CreateObject('booking.sopurchase_order');

            // Get application IDs from payment order
            $application_ids = $soapplication->get_application_from_payment_order($remote_order_id);

            if (!empty($application_ids)) {
                foreach ($application_ids as $application_id) {
                    // Cancel blocks for this application to free up resources
                    $this->cancelBlocksForApplication($application_id);

                    // Delete purchase orders
                    $sopurchase_order->delete_purchase_order($application_id);

                    // Delete the application
                    $soapplication->delete_application($application_id);
                }

                // Update payment status to voided once for all applications
                $soapplication->update_payment_status($remote_order_id, 'voided', $operation);
            }

            $this->db->commit();

            // Set cancelled message
            \App\modules\phpgwapi\services\Cache::message_set('cancelled');

            return true;

        } catch (Exception $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Update payment status for an order
     * Wrapper around legacy soapplication method
     *
     * @param string $remote_order_id Payment order ID
     * @param string $status New status (pending, completed, voided)
     * @param string $operation Vipps operation
     * @return bool Success status
     */
    public function updatePaymentStatus(string $remote_order_id, string $status, string $operation): bool
    {
        try {
            $soapplication = CreateObject('booking.soapplication');
            $soapplication->update_payment_status($remote_order_id, $status, $operation);
            return true;
        } catch (Exception $e) {
            error_log("Error updating payment status: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Update all partial applications with contact and organization info
     *
     * @param string $session_id Current session ID
     * @param array $data Contact and organization information
     * @return array Updated applications
     * @throws ParentApplicationChoiceException If the choice of parent application is refused; nothing is changed
     * @throws Exception If update fails
     */
    public function checkoutPartials(string $session_id, array $data, ?array $onlyApplicationIds = null, bool $skipContactUpdate = false): array
    {
        // building_parent_ids maps a building id to the application its applications are combined under
        if (isset($data['building_parent_ids']) && !is_array($data['building_parent_ids'])) {
            throw new ParentApplicationChoiceException('Parent application not found');
        }

        try
        {
            $this->db->beginTransaction();

            if ($skipContactUpdate) {
                // Contact info already saved — just fetch the current partials and clear session_id to finalize
                $updatedApplications = $this->getPartialApplications($session_id);
                foreach ($updatedApplications as $app) {
                    $this->patchApplicationMainData(['session_id' => null], $app['id']);
                }
            } else {
                // First update all applications with contact info and validate limits
                $updatedApplications = $this->updateApplicationsWithContactInfo($session_id, $data);
            }

            // If filtering by specific application IDs, only process those
            if ($onlyApplicationIds !== null) {
                $updatedApplications = array_values(array_filter($updatedApplications, function ($app) use ($onlyApplicationIds) {
                    return in_array($app['id'], $onlyApplicationIds);
                }));
            }

            // Handle parent_id selection per building (same logic as updateApplicationsWithContactInfo)
            $buildingParentIds = $data['building_parent_ids'] ?? [];

            // If legacy parent_id is provided, convert to new format
            if (isset($data['parent_id']) && empty($buildingParentIds)) {
                $legacyParentId = self::applicationIdOrNull($data['parent_id']);
                foreach ($updatedApplications as $app) {
                    if ($legacyParentId !== null && (int)$app['id'] === $legacyParentId && empty($app['recurring_info'])) {
                        $buildingParentIds[$app['building_id']] = $legacyParentId;
                        break;
                    }
                }
            }

            // Generate fallback parent_ids per building if not provided
            if (empty($buildingParentIds)) {
                foreach ($updatedApplications as $app) {
                    if (empty($app['recurring_info'])) {
                        if (!isset($buildingParentIds[$app['building_id']])) {
                            $buildingParentIds[$app['building_id']] = $app['id'];
                        }
                    }
                }
            }

            // Validate parent_id building constraints; the parent ids written below are the ones checked here
            if (!empty($buildingParentIds)) {
                $buildingParentIds = $this->validateBuildingParentIdConstraints($updatedApplications, $buildingParentIds);
            }
            $finalUpdatedApplications = [];
            $skippedApplications = [];
            $collisionDebugInfo = []; // Debug information for collisions

            // A combined cart that mixes direct-booking and case-managed resources must
            // NOT auto-confirm the direct part: the whole building group is left to the
            // case officer so status/calendar stay consistent and the applicant is not
            // partially committed (see issue #1132). Flag each building group that
            // contains a case-managed resource (a non-recurring application with a
            // resource that is not directly bookable right now).
            $buildingHasCaseManaged = [];
            foreach ($updatedApplications as $app)
            {
                if (!empty($app['recurring_info'])) {
                    continue; // recurring applications are always reviewed individually
                }
                if ($this->applicationHasCaseManagedResource($app)) {
                    $buildingHasCaseManaged[$app['building_id']] = true;
                }
            }

            foreach ($updatedApplications as $application)
            {
                // First check if eligible for direct booking without checking collisions
                $isEligibleForDirectBooking = $this->isEligibleForDirectBooking($application);

                // Hold the direct part for case handling when its building group also
                // contains a case-managed resource (mixed cart) — don't auto-accept it.
                $heldForMixedGroup = empty($application['recurring_info'])
                    && !empty($buildingHasCaseManaged[$application['building_id']]);

                if ($isEligibleForDirectBooking && !$heldForMixedGroup)
                {
                    // Check for collisions separately with detailed debug info
                    $hasCollision = false;
                    $applicationCollisionInfo = [];

                    foreach ($application['dates'] as $date)
                    {
                        $collisionCheck = $this->applicationRepository->checkCollisionWithDebug(
                            $application['resources'],
                            $date['from_'],
                            $date['to_'],
                            $application['session_id']
                        );

                        if ($collisionCheck['has_collision']) {
                            $hasCollision = true;
                            $applicationCollisionInfo[] = $collisionCheck;
                        }
                    }

                    // If direct booking eligible but has collision, reject it and don't continue with it
                    if ($hasCollision)
                    {
                        $collisionDebugInfo[$application['id']] = $applicationCollisionInfo;

                        // Reject the application with collision
                        $updateData = [
                            'status' => 'REJECTED',
                            // Don't set parent_id for recurring applications - they are processed individually
                            'parent_id' => (!empty($application['recurring_info'])) ? null : ($buildingParentIds[$application['building_id']] ?? null)
                        ];

                        $this->patchApplicationMainData($updateData, $application['id']);
                        $skippedApplications[] = array_merge($application, $updateData);

                        // Skip sending notification and adding to updated list
                        continue;
                    }
                    else
                    {
                        // No collision - check if it's a repeating application
                        // Repeating direct bookings should be sent for review, not auto-accepted
                        if (!empty($application['recurring_info']))
                        {
                            // Treat as normal repeating application - sent for review
                            $updateData = [
                                'status' => 'NEW',
                                'parent_id' => null // Don't set parent_id for recurring applications
                            ];
                            $this->patchApplicationMainData($updateData, $application['id']);
                        }
                        else
                        {
                            // Proceed with direct booking auto-acceptance
                            $updateData = [
                                'status' => 'ACCEPTED',
                                'parent_id' => $buildingParentIds[$application['building_id']] ?? null
                            ];
                            $this->patchApplicationMainData($updateData, $application['id']);
                            $this->createEventForApplication($application['id']);
                        }
                    }
                } else
                {
                    // Not eligible for direct booking - process normally
                    $updateData = [
                        'status' => 'NEW',
                        // Don't set parent_id for recurring applications - they are processed individually
                        'parent_id' => (!empty($application['recurring_info'])) ? null : ($buildingParentIds[$application['building_id']] ?? null)
                    ];

                    $this->patchApplicationMainData($updateData, $application['id']);
                }

                // Add to updated list but don't send notification yet
                $finalUpdatedApplications[] = array_merge($application, $updateData);
            }

            // Group applications by parent_id for email notifications
            $this->sendGroupedApplicationNotifications($finalUpdatedApplications);

            $this->db->commit();
            return [
                'updated' => $finalUpdatedApplications,
                'skipped' => $skippedApplications,
                'debug_collisions' => $collisionDebugInfo
            ];

        } catch (Exception $e)
        {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Create events for an application that has been accepted for direct booking
     */
    private function createEventForApplication(int $applicationId): void
    {
        $eventService = new EventService();
        $lastEventId = null;

        $startedTransaction = false;
        try
        {
            // Check if a transaction is already in progress
            if (!$this->db->inTransaction())
            {
                $this->db->beginTransaction();
                $startedTransaction = true;
            }

            // Fetch the most up-to-date application data
            $application = $this->getFullApplication($applicationId);

            if (!$application) {
                throw new Exception("Application not found with ID: {$applicationId}");
            }

            // Convert to array for compatibility with EventService
            $applicationData = (array)$application;

            // Create an event for each date
            foreach ($applicationData['dates'] as $date)
            {
                $eventId = $eventService->createFromApplication($applicationData, $date);
                $lastEventId = $eventId;
            }

            // Update ID strings (legacy format)
            $eventService->repository->updateIdString();

            // Handle purchase orders using the legacy system
            if ($lastEventId)
            {
                createObject('booking.sopurchase_order')->identify_purchase_order(
                    $applicationId,
                    $lastEventId,
                    'event'
                );
            }

            // Only commit if we started the transaction
            if ($startedTransaction)
            {
                $this->db->commit();
            }
        } catch (Exception $e)
        {
            // Only rollback if we started the transaction
            if ($startedTransaction && $this->db->inTransaction())
            {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Check if application is eligible for direct booking
     */
    private function isEligibleForDirectBooking(array $application): bool
    {
        // Check if all resources have direct booking enabled
        $sql = "SELECT r.*, br.building_id,
            r.booking_limit_number,
            r.booking_limit_number_horizont
            FROM bb_resource r
            JOIN bb_application_resource ar ON r.id = ar.resource_id
            JOIN bb_building_resource br ON r.id = br.resource_id
            WHERE ar.application_id = :application_id";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([':application_id' => $application['id']]);
        $resources = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $ssn = $this->userHelper->ssn;

        foreach ($resources as $resource)
        {
            // Check if direct booking is enabled and the date is valid
            if (empty($resource['direct_booking']) || time() < $resource['direct_booking'])
            {
                return false;
            }

            // Check booking limits for the user
            if ($resource['booking_limit_number_horizont'] > 0 &&
                $resource['booking_limit_number'] > 0 &&
                $ssn)
            {
                $user_session_id = $this->userHelper->get_session_id();
                if ($user_session_id) {
                    $limit_reached = $this->checkBookingLimit(
                        $user_session_id,
                        $resource['id'],
                        $ssn,
                        $resource['booking_limit_number_horizont'],
                        $resource['booking_limit_number']
                    );
                } else {
                    // Skip limit check if no session available
                    $limit_reached = false;
                }

                if ($limit_reached)
                {
                    return false;
                }
            }
        }

        return true; // Eligible for direct booking
    }

    /**
     * Whether an application contains at least one case-managed resource — i.e. a
     * resource that is not directly bookable right now (no direct_booking set, or its
     * direct_booking activation timestamp is in the future). Mirrors the per-resource
     * direct-booking test in isEligibleForDirectBooking(), but ignores booking-limit
     * reasons so only the resource type drives the "mixed cart" decision.
     */
    private function applicationHasCaseManagedResource(array $application): bool
    {
        $sql = "SELECT 1
            FROM bb_resource r
            JOIN bb_application_resource ar ON r.id = ar.resource_id
            WHERE ar.application_id = :application_id
              AND (r.direct_booking IS NULL OR r.direct_booking = 0 OR r.direct_booking > :now)
            LIMIT 1";

        $stmt = $this->db->prepare($sql);
        $stmt->bindValue(':application_id', $application['id'], PDO::PARAM_INT);
        $stmt->bindValue(':now', time(), PDO::PARAM_INT);
        $stmt->execute();

        return (bool) $stmt->fetchColumn();
    }

    /**
     * Helper function to check if user has too many direct bookings of type
     */
    private function checkBookingLimit(
        string $session_id,
        int    $resource_id,
        string $ssn,
        int    $horizon_days,
        int    $limit
    ): bool
    {
        // Get user's current booking count
        $count = $this->getUserBookingCount($resource_id, $ssn, $horizon_days);
        return $count >= $limit;
    }

    /**
     * Helper method to get user's current booking count
     */
    private function getUserBookingCount(int $resourceId, string $ssn, int $horizonDays): int
    {
        // PostgreSQL uses a different interval syntax
        $sql = "SELECT COUNT(*) as count
            FROM bb_application a
            JOIN bb_application_resource ar ON a.id = ar.application_id
            WHERE ar.resource_id = :resource_id
            AND a.customer_ssn = :ssn
            AND a.created >= NOW() - (INTERVAL '1 day' * :horizon_days)
            AND a.status NOT IN ('REJECTED', 'CANCELLED')
            AND a.active = 1";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':resource_id' => $resourceId,
            ':ssn' => $ssn,
            ':horizon_days' => $horizonDays
        ]);

        $result = $stmt->fetch(\PDO::FETCH_ASSOC);
        return (int)$result['count'];
    }

    /**
     * Validate checkout data
     */
    private function validateCheckoutData(array $data): array
    {
        $errors = [];

        // Basic required field validation
        $required_fields = [
            'contactName' => 'Contact name',
            'contactEmail' => 'Contact email',
            'contactPhone' => 'Contact phone',
            'street' => 'Street address',
            'zipCode' => 'Zip code',
            'city' => 'City',
            'organizerName' => 'Organizer name',
            'customerType' => 'Customer type'
        ];

        foreach ($required_fields as $field => $label)
        {
            if (empty($data[$field]))
            {
                $errors[] = "{$label} is required";
            }
        }

        // Email validation
        if (!empty($data['contactEmail']))
        {
            $validator = \App\Validation\FieldRule::email(array(), array(
                'invalid' => '%field% contains an invalid email'
            ));
            try
            {
                $validator->clean($data['contactEmail']);
            } catch (\App\Validation\ValidationFailedException $e)
            {
                $errors[] = 'Invalid email format';
            }
        }

        // Zip code validation
        if (!empty($data['zipCode']) && !preg_match('/^\d{4}$/', $data['zipCode']))
        {
            $errors[] = 'Invalid zip code format';
        }

        // Phone number validation
        if (!empty($data['contactPhone']) && strlen($data['contactPhone']) < 8)
        {
            $errors[] = 'Phone number must be at least 8 digits';
        }

        // Organization number validation if organization type
        if ($data['customerType'] === 'organization_number')
        {
            if (empty($data['organizationNumber']))
            {
                $errors[] = 'Organization number is required for organization bookings';
            } else
            {
                try
                {
                    $validator = \App\Validation\FieldRule::orgNumber();
                    $validator->clean($data['organizationNumber']);
                } catch (\App\Validation\ValidationFailedException $e)
                {
                    $errors[] = 'Invalid organization number';
                }
            }
        }

        // SSN validation if provided through POST
        if ($data['customerType'] === 'ssn' && !empty($_POST['customer_ssn']))
        {
            try
            {
                $validator = \App\Validation\FieldRule::ssn();
                $validator->clean($_POST['customer_ssn']);
            } catch (\App\Validation\ValidationFailedException $e)
            {
                $errors[] = 'Invalid SSN';
            }
        }

        // Validate organization name is provided if organization number is provided
        if (!empty($data['organizationNumber']) && empty($data['organizationName']))
        {
            $errors[] = 'Organization name is required when organization number is provided';
        }

        // Validate customer type is valid
        if (!in_array($data['customerType'], ['ssn', 'organization_number']))
        {
            $errors[] = 'Invalid customer type';
        }

        // Event title and organizer name length validation
        if (strlen($data['eventTitle']) > 255)
        {
            $errors[] = 'Event title is too long (maximum 255 characters)';
        }
        if (strlen($data['organizerName']) > 255)
        {
            $errors[] = 'Organizer name is too long (maximum 255 characters)';
        }

        return $errors;
    }

    /**
     * Send grouped notifications for applications with the same parent_id
     */
    private function sendGroupedApplicationNotifications(array $applications): void
    {
        if (empty($applications)) {
            return;
        }

        // Group applications by parent_id (null parent_id gets grouped with its own id)
        $groupedApplications = [];
        foreach ($applications as $application) {
            $groupKey = $application['parent_id'] ?? $application['id'];
            if (!isset($groupedApplications[$groupKey])) {
                $groupedApplications[$groupKey] = [];
            }
            $groupedApplications[$groupKey][] = $application;
        }

        // Send email for each group
        foreach ($groupedApplications as $groupKey => $group) {
            if (count($group) > 1) {
                // Multiple applications with same parent_id - send grouped email
                $this->sendGroupApplicationNotification($group);
            } else {
                // Single application - send individual email
                $this->sendApplicationNotification($group[0]['id']);
            }
        }
    }

    /**
     * Send notification for a group of applications using modern EmailService
     */
    private function sendGroupApplicationNotification(array $applications): void
    {
        if (empty($applications)) {
            return;
        }

        // Get full application data for each application
        $fullApplications = [];
        foreach ($applications as $application) {
            $fullApp = $this->getFullApplication($application['id']);
            if ($fullApp) {
                $_application = (array)$fullApp;
                $resources_array = $_application['resources'] ?? [];

                // Extract only the id values from the resources array
                $_application['resources'] = array_map(function($resource) {
                    return is_array($resource) ? (int)$resource['id'] : (int)$resource;
                }, $resources_array);

                $fullApplications[] = $_application;
            }
        }

        if (!empty($fullApplications)) {
            // Determine if this is a newly created application
            $created = $fullApplications[0]['status'] === 'NEW';

            // Use modern EmailService group notification
            $this->emailService->sendApplicationGroupNotification($fullApplications, $created);
        }
    }

    /**
     * Send notification for completed application using modern EmailService (single application)
     */
    private function sendApplicationNotification(int $application_id): void
    {
        $application = $this->getFullApplication($application_id);

        if ($application)
        {
            $_application = (array)$application;
            $resources_array = $_application['resources'] ?? [];

            // Extract only the id values from the resources array (each resource is array('id' => 1, 'name' => 'name'))
            $_application['resources'] = array_map(function($resource) {
                return is_array($resource) ? (int)$resource['id'] : (int)$resource;
            }, $resources_array);

            // Determine if this is a newly created application
            $created = $_application['status'] === 'NEW';

            // Use modern EmailService instead of legacy method
            $this->emailService->sendApplicationNotification($_application, $created);

            // Handle additional notifications to case officers (BCC functionality)
            if ($created)
            {
                $this->emailService->sendCaseOfficerNotifications($_application);
            }

            // Handle SMS notifications (legacy functionality preserved)
            if ($created)
            {
                $this->emailService->sendSmsNotifications($_application);
            }
        }
    }

    /**
     * Pre-validate applications for checkout without making changes
     *
     * @param string $session_id Current session ID
     * @param array $data Contact and organization information
     * @return array Validation results with potential issues
     */
    public function validateCheckout(string $session_id, array $data): array
    {
        // Validate checkout data
        $dataErrors = $this->validateCheckoutData($data);
        if (!empty($dataErrors)) {
            return [
                'valid' => false,
                'data_errors' => $dataErrors,
                'applications' => []
            ];
        }

        // Get all applications for this session
        $applications = $this->getPartialApplications($session_id);
        if (empty($applications)) {
            return [
                'valid' => false,
                'error' => 'No partial applications found for checkout',
                'applications' => []
            ];
        }

        // Check resource booking limits across all applications
        $resourceBookings = [];
        foreach ($applications as $application) {
            foreach ($application['resources'] as $resource) {
                $resourceId = $resource['id'];
                if (!isset($resourceBookings[$resourceId])) {
                    $resourceBookings[$resourceId] = 0;
                }
                $resourceBookings[$resourceId]++;
            }
        }

        $limitErrors = [];
        $ssn = $this->userHelper->ssn;
        if ($ssn) {
            foreach ($resourceBookings as $resourceId => $count) {
                // Get resource details
                $sql = "SELECT r.name, r.booking_limit_number, r.booking_limit_number_horizont
                FROM bb_resource r
                WHERE r.id = :id";
                $stmt = $this->db->prepare($sql);
                $stmt->bindParam(':id', $resourceId, \PDO::PARAM_INT);
                $stmt->execute();
                $resource = $stmt->fetch(\PDO::FETCH_ASSOC);

                if ($resource && $resource['booking_limit_number'] > 0 && $resource['booking_limit_number_horizont'] > 0) {
                    // Get existing bookings count
                    $existingCount = $this->getUserBookingCount($resourceId, $ssn, $resource['booking_limit_number_horizont']);

                    // Calculate total bookings after checkout
                    $totalBookings = $existingCount + $count;

                    // Check if limit would be exceeded
                    if ($totalBookings > $resource['booking_limit_number']) {
                        $limitErrors[] = [
                            'resource_id' => $resourceId,
                            'resource_name' => $resource['name'],
                            'current_bookings' => $existingCount,
                            'additional_bookings' => $count,
                            'max_allowed' => $resource['booking_limit_number'],
                            'time_period_days' => $resource['booking_limit_number_horizont'],
                            'message' => "Quantity limit would be exceeded for {$resource['name']}: You already have {$existingCount} " .
                                "bookings and are trying to add {$count} more, which would exceed the maximum " .
                                "of {$resource['booking_limit_number']} bookings within {$resource['booking_limit_number_horizont']} days"
                        ];
                    }
                }
            }
        }

        // If there are global limit errors, return immediately
        if (!empty($limitErrors)) {
            return [
                'valid' => false,
                'limit_errors' => $limitErrors,
                'applications' => []
            ];
        }

        // Check each application individually
        $applicationResults = [];
        $debugCollisions = []; // Store all collision debug information

        foreach ($applications as $application) {
            $result = [
                'id' => $application['id'],
                'valid' => true,
                'issues' => [],
                'would_be_direct_booking' => false
            ];

            // «Deaktiver søknad»: the checkout itself refuses a cart that holds such a resource (ref #1567)
            $refusedResources = (new ApplicationDeactivation($this->db))->deactivated(
                array_column($application['resources'], 'id'),
                $application['building_id'] ?? null
            );
            if (!empty($refusedResources)) {
                $result['valid'] = false;
                $result['issues'][] = [
                    'type' => ApplicationDeactivatedException::CODE,
                    'message' => 'Applications are deactivated for this resource',
                    'translationKey' => ApplicationDeactivatedException::CODE,
                    'resource_ids' => array_column($refusedResources, 'id'),
                    'resource_names' => array_column($refusedResources, 'name'),
                ];
            }

            // Check if eligible for direct booking
            $isEligibleForDirectBooking = $this->isEligibleForDirectBooking($application);
            $result['would_be_direct_booking'] = $isEligibleForDirectBooking;

            if ($isEligibleForDirectBooking) {
                // Check for collisions with detailed debug info
                $collisionDates = [];
                $collisionDebugInfo = [];
                foreach ($application['dates'] as $date) {
                    $collisionCheck = $this->applicationRepository->checkCollisionWithDebug(
                        $application['resources'],
                        $date['from_'],
                        $date['to_'],
                        $application['session_id']
                    );

                    if ($collisionCheck['has_collision']) {
                        $collisionDates[] = [
                            'from' => $date['from_'],
                            'to' => $date['to_']
                        ];
                        $collisionDebugInfo[] = $collisionCheck;
                    }
                }


                if (!empty($collisionDates)) {
                    $result['valid'] = false;
                    $result['issues'][] = [
                        'type' => 'collision',
                        'dates' => $collisionDates,
                        'message' => 'Collision detected for dates that would be direct booked',
                        'debug_collision_details' => $collisionDebugInfo
                    ];

                    // Also store in our global debug array
                    $debugCollisions[$application['id']] = $collisionDebugInfo;
                }
            }

            $applicationResults[] = $result;
        }

        return [
            'valid' => !count(array_filter($applicationResults, function($result) { return !$result['valid']; })),
            'applications' => $applicationResults,
            'debug_collisions' => $debugCollisions
        ];
    }

    // createSimpleBooking() and autoAssignMandatoryArticles() removed —
    // all simple bookings now routed through Node FIFO queue via Redis.
    // See ApplicationController::createSimpleApplication.
    /**
     * Check if a timeslot is available for simple booking
     *
     * @param int $resourceId Resource ID
     * @param string $from Start datetime
     * @param string $to End datetime
     * @param string $session_id Session ID
     * @return array Availability details
     */
    public function checkSimpleBookingAvailability(int $resourceId, string $from, string $to, string $session_id): array
    {
        // Check if resource supports simple booking
        $resource = $this->getSimpleBookingResource($resourceId);

        if (!$resource)
        {
            return [
                'available' => false,
                'supports_simple_booking' => false,
                'message' => 'Resource does not support simple booking'
            ];
        }

        // «Deaktiver søknad» on the building or the resource refuses the booking (ref #1567)
        if (!empty($resource['application_deactivated']))
        {
            return [
                'available' => false,
                'supports_simple_booking' => true,
                'application_deactivated' => true,
                'message' => 'Applications are deactivated for this resource'
            ];
        }

        // Check if there's already a block for this session
        $blockExists = $this->applicationRepository->checkBlockExists($session_id, $resourceId, $from, $to);
        if ($blockExists)
        {
            return [
                'available' => true,
                'supports_simple_booking' => true,
                'message' => 'Timeslot is already blocked for your session'
            ];
        }

        // Initialize variables to store detailed overlap information
        $available = true;
        $overlapReason = null;
        $overlapType = null;
        $overlapEvent = null;

        // Use bobooking's check_if_resurce_is_taken for detailed checking
        $bobooking = CreateObject('booking.bobooking');

        // Convert datetime strings to DateTime objects
        $timezone = !empty($this->userSettings['preferences']['common']['timezone']) ?
            $this->userSettings['preferences']['common']['timezone'] : 'UTC';
        $DateTimeZone = new \DateTimeZone($timezone);
        $fromDateTime = new \DateTime($from, $DateTimeZone);
        $toDateTime = new \DateTime($to, $DateTimeZone);

        // Get events for the resource to check against using BuildingScheduleService
        $events = $this->getResourceEventsForBookingCheck($resourceId, $fromDateTime, $toDateTime);

        // Use detailed check function
        $overlap_result = $bobooking->check_if_resurce_is_taken($resource, $fromDateTime, $toDateTime, $events);

        // Process the overlap result
        if (is_array($overlap_result)) {
            // Detailed result with status, reason, type, and event
            $available = !(bool)$overlap_result['status'];
            $overlapReason = $overlap_result['reason'] ?? null;
            $overlapType = $overlap_result['type'] ?? null;
            $overlapEvent = $overlap_result['event'] ?? null;
        } else {
            // Simple boolean result
            $available = !$overlap_result;
        }

        // Check booking limits if the timeslot is available
        $limitInfo = null;
        $ssn = $this->userHelper->ssn;
        if ($available && $ssn && $resource['booking_limit_number'] > 0 && $resource['booking_limit_number_horizont'] > 0)
        {
            $currentBookings = $this->getUserBookingCount($resourceId, $ssn, $resource['booking_limit_number_horizont']);
            $limitInfo = [
                'current_bookings' => $currentBookings,
                'max_allowed' => $resource['booking_limit_number'],
                'time_period_days' => $resource['booking_limit_number_horizont']
            ];

            // Check if user has exceeded their limit
            if ($currentBookings >= $resource['booking_limit_number'])
            {
                return [
                    'available' => false,
                    'supports_simple_booking' => true,
                    'message' => "You have reached the maximum allowed bookings ({$resource['booking_limit_number']}) for this resource within {$resource['booking_limit_number_horizont']} days",
                    'limit_info' => $limitInfo,
                    'overlap_reason' => 'booking_limit_exceeded',
                    'overlap_type' => 'disabled'
                ];
            }
        }

        // Build the response with detailed information
        $response = [
            'available' => $available,
            'supports_simple_booking' => true,
            'limit_info' => $limitInfo
        ];

        // Add detailed overlap information if not available
        if (!$available) {
            $response['message'] = $this->getOverlapMessage($overlapReason, $overlapType);
            $response['overlap_reason'] = $overlapReason;
            $response['overlap_type'] = $overlapType;

            // Add event details if available
            if ($overlapEvent) {
                $response['overlap_event'] = $overlapEvent;
            }
        } else {
            $response['message'] = 'Timeslot is available';
        }

        return $response;
    }

    /**
     * Get a human-readable message for overlap reasons
     *
     * @param string|null $reason The overlap reason
     * @param string|null $type The overlap type
     * @return string The human-readable message
     */
    private function getOverlapMessage(?string $reason, ?string $type): string
    {
        if (!$reason) {
            return 'Timeslot is not available';
        }

        switch ($reason) {
            case 'time_in_past':
                return 'Booking time is in the past';
            case 'complete_overlap':
                return 'Timeslot is already booked';
            case 'complete_containment':
                return 'Another booking exists within this timeslot';
            case 'start_overlap':
                return 'Timeslot overlaps with the start of another booking';
            case 'end_overlap':
                return 'Timeslot overlaps with the end of another booking';
            default:
                return 'Timeslot is not available: ' . $reason;
        }
    }

    /**
     * Get resource information for simple booking with caching
     *
     * @param int $resourceId The resource ID to query
     * @return array|false Resource data or false if not found/eligible
     */
    public function getSimpleBookingResource(int $resourceId)
    {
        // Use static cache to avoid repeated DB queries in the same request
        static $resourceCache = [];

        // Check if we have this resource in cache
        if (isset($resourceCache[$resourceId])) {
            return $resourceCache[$resourceId];
        }

        // This lookup is given no building (the method has no caller; the live timeslot path is Node's processBooking,
        // which names one), so «Deaktiver søknad» is judged as for a payload without a building: the resource's flag or
        // ANY holding building's flag (ref #1567)
        $sql = "SELECT r.*, br.building_id, " . ApplicationDeactivation::deactivatedSql('r') . " AS application_deactivated
            FROM bb_resource r
            JOIN bb_building_resource br ON r.id = br.resource_id
            WHERE r.id = :id
            AND r.active = 1
            AND r.simple_booking = 1";

        $stmt = $this->db->prepare($sql);
        $stmt->bindParam(':id', $resourceId, \PDO::PARAM_INT);
        $stmt->execute();

        // Store in cache and return
        $resourceCache[$resourceId] = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $resourceCache[$resourceId];
    }

    /**
     * Get resource events for booking availability check
     *
     * This method directly queries for blocks, events and applications (including NEWPARTIAL1)
     * to ensure accurate overlap detection
     *
     * @param int $resourceId The resource ID
     * @param \DateTime $from Start datetime
     * @param \DateTime $to End datetime
     * @return array Events formatted for check_if_resurce_is_taken
     */
    private function getResourceEventsForBookingCheck(int $resourceId, \DateTime $from, \DateTime $to): array
    {
        // Debug
        error_log("Resource $resourceId check from " . $from->format('Y-m-d H:i:s') . " to " . $to->format('Y-m-d H:i:s'));

        // Format dates for SQL
        $from_date = $from->format('Y-m-d H:i:s');
        $to_date = $to->format('Y-m-d H:i:s');

        // Combine all events
        $formattedEvents = [];

        try {
            // First get all applications (INCLUDING NEWPARTIAL1)
            // This should use the exact same date overlap algorithm as checkCollisionWithDebug
            $sql = "SELECT a.id, ad.from_, ad.to_, 'application' as type, a.status
                    FROM bb_application a
                    JOIN bb_application_resource ar ON a.id = ar.application_id
                    JOIN bb_application_date ad ON a.id = ad.application_id
                    WHERE ar.resource_id = :resource_id
                    AND a.active = 1
                    AND a.status != 'REJECTED'
                    AND ((ad.from_ BETWEEN :from_date AND :to_date)
                        OR (ad.to_ BETWEEN :from_date AND :to_date)
                        OR (:from_date BETWEEN ad.from_ AND ad.to_)
                        OR (:to_date BETWEEN ad.from_ AND ad.to_))";

            $stmt = $this->db->prepare($sql);
            $stmt->execute([
                ':resource_id' => $resourceId,
                ':from_date' => $from_date,
                ':to_date' => $to_date
            ]);
            $applications = $stmt->fetchAll(\PDO::FETCH_ASSOC);

            // Get blocks
            $sql = "SELECT b.id, b.from_, b.to_, 'block' as type, b.session_id as status
                    FROM bb_block b
                    WHERE b.resource_id = :resource_id
                    AND b.active = 1
                    AND ((b.from_ BETWEEN :from_date AND :to_date)
                        OR (b.to_ BETWEEN :from_date AND :to_date)
                        OR (:from_date BETWEEN b.from_ AND b.to_)
                        OR (:to_date BETWEEN b.from_ AND b.to_))";

            $stmt = $this->db->prepare($sql);
            $stmt->execute([
                ':resource_id' => $resourceId,
                ':from_date' => $from_date,
                ':to_date' => $to_date
            ]);
            $blocks = $stmt->fetchAll(\PDO::FETCH_ASSOC);

            // Get events
            $sql = "SELECT e.id, e.from_, e.to_, 'event' as type, 'ACCEPTED' as status
                    FROM bb_event e
                    JOIN bb_event_resource er ON e.id = er.event_id
                    WHERE er.resource_id = :resource_id
                    AND e.active = 1
                    AND ((e.from_ BETWEEN :from_date AND :to_date)
                        OR (e.to_ BETWEEN :from_date AND :to_date)
                        OR (:from_date BETWEEN e.from_ AND e.to_)
                        OR (:to_date BETWEEN e.from_ AND e.to_))";

            $stmt = $this->db->prepare($sql);
            $stmt->execute([
                ':resource_id' => $resourceId,
                ':from_date' => $from_date,
                ':to_date' => $to_date
            ]);
            $events = $stmt->fetchAll(\PDO::FETCH_ASSOC);

            // Process applications
            foreach ($applications as $app) {
                $formattedEvent = [
                    'from_' => $app['from_'],
                    'to_' => $app['to_'],
                    'resources' => [$resourceId],
                    'type' => 'application',
                    'id' => $app['id'],
                    'status' => $app['status'] ?? null
                ];
                $formattedEvents[] = $formattedEvent;
            }

            // Process blocks
            foreach ($blocks as $block) {
                $formattedEvent = [
                    'from_' => $block['from_'],
                    'to_' => $block['to_'],
                    'resources' => [$resourceId],
                    'type' => 'block',
                    'id' => $block['id'],
                    'status' => $block['status'] ?? null
                ];
                $formattedEvents[] = $formattedEvent;
            }

            // Process events
            foreach ($events as $event) {
                $formattedEvent = [
                    'from_' => $event['from_'],
                    'to_' => $event['to_'],
                    'resources' => [$resourceId],
                    'type' => 'event',
                    'id' => $event['id'],
                    'status' => $event['status'] ?? 'ACCEPTED'
                ];
                $formattedEvents[] = $formattedEvent;
            }

            error_log("Found " . count($formattedEvents) . " events/blocks/applications for resource");

        } catch (\Exception $e) {
            error_log("Error in getResourceEventsForBookingCheck: " . $e->getMessage());
            // Even with an error, we continue with whatever events we found
        }

        // Return in the expected format
        return [
            'results' => $formattedEvents
        ];
    }

    /**
     * Cancel blocks for an application
     *
     * @param int $applicationId Application ID
     * @return bool True if blocks were cancelled
     */
    public function cancelBlocksForApplication(int $applicationId): bool
    {
        try
        {
            // Get application details
            $application = $this->getApplicationById($applicationId);
            if (!$application || empty($application['session_id']))
            {
                return false;
            }

            // Get dates and resources
            $dates = $this->applicationRepository->fetchDates($applicationId);
            $resourceIds = [];
            $resources = $this->applicationRepository->fetchResources($applicationId);
            foreach ($resources as $resource)
            {
                $resourceIds[] = $resource['id'];
            }

            if (empty($dates) || empty($resourceIds))
            {
                return false;
            }

            // Log that we're canceling blocks
            error_log("Canceling blocks for application #{$applicationId}, session: {$application['session_id']}, resources: " . implode(',', $resourceIds));

            // Cancel blocks
            $placeholders = implode(',', array_fill(0, count($resourceIds), '?'));
            $params = [$application['session_id']];
            $params = array_merge($params, $resourceIds);

            $totalUpdated = 0;
            foreach ($dates as $date)
            {
                $sql = "UPDATE bb_block SET active = 0
                    WHERE session_id = ?
                    AND resource_id IN ($placeholders)
                    AND from_ = ?
                    AND to_ = ?";

                $stmt = $this->db->prepare($sql);
                $stmt->execute(array_merge($params, [$date['from_'], $date['to_']]));
                $totalUpdated += $stmt->rowCount();
            }

            error_log("Cancelled {$totalUpdated} blocks for application #{$applicationId}");
            return true;
        } catch (\Exception $e)
        {
            error_log("Error cancelling blocks: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Explicitly clear blocks and cache locks for a resource and time slot
     *
     * This should be called after a successful registration or when we're sure
     * the booking process is complete (whether successful or not)
     *
     * @param int $resourceId Resource ID
     * @param string $from Start time
     * @param string $to End time
     * @param string $sessionId Session ID
     * @return bool True if successful
     */
    public function clearBlocksAndLocks(int $resourceId, string $from, string $to, string $sessionId): bool
    {
        try {
            // Clear the specific timeslot lock
            $lockKey = "timeslot_lock_{$resourceId}_{$from}_{$to}";
            \App\modules\phpgwapi\services\Cache::system_clear('booking', $lockKey);

            // Clear resource-level locks if this session owns them
            $resourceBookingFlag = "resource_booking_in_progress_{$resourceId}";
            $resourceBookingDetails = "resource_booking_details_{$resourceId}";

            $currentLock = \App\modules\phpgwapi\services\Cache::system_get('booking', $resourceBookingFlag);
            if ($currentLock === $sessionId) {
                \App\modules\phpgwapi\services\Cache::system_clear('booking', $resourceBookingFlag);
                \App\modules\phpgwapi\services\Cache::system_clear('booking', $resourceBookingDetails);
            }

            // Update blocks in the database
            $sql = "UPDATE bb_block SET active = 0
                WHERE session_id = :session_id
                AND resource_id = :resource_id
                AND from_ = :from
                AND to_ = :to";

            $stmt = $this->db->prepare($sql);
            $stmt->execute([
                ':session_id' => $sessionId,
                ':resource_id' => $resourceId,
                ':from' => $from,
                ':to' => $to
            ]);

            $updatedCount = $stmt->rowCount();
            error_log("Cleared {$updatedCount} blocks and locks for resource {$resourceId}, time {$from} to {$to}, session {$sessionId}");

            return true;
        } catch (\Exception $e) {
            error_log("Error clearing blocks and locks: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Get articles by resources without requiring an application
     */
    public function getArticlesByResources(array $resourceIds): array
    {
        return $this->articleRepository->getArticlesByResources($resourceIds);
    }

    /**
     * An application id as checkout accepts one: an int, or a string of up to ten digits without a leading zero,
     * from 1 to 2147483647. Anything else gives null.
     */
    private static function applicationIdOrNull(mixed $value): ?int
    {
        if (is_string($value) && preg_match('/^[1-9][0-9]{0,9}\z/', $value) === 1) {
            $value = (int)$value;
        }

        return is_int($value) && $value >= 1 && $value <= 2147483647 ? $value : null;
    }

    /**
     * Validate that all applications that will get the same parent_id belong to the same building
     * This method handles per-building parent ID assignments
     *
     * A building's parent must be one of the given applications (the session's own applications in this checkout),
     * named by its id, and in that building.
     *
     * @param array $applications List of applications
     * @param array $buildingParentIds Array of building_id => parent_id mappings
     * @return array The same building_id => parent_id mappings, each parent_id the application id that was checked
     * @throws ParentApplicationChoiceException If a building's parent is not one of the applications or in another building
     */
    private function validateBuildingParentIdConstraints(array $applications, array $buildingParentIds): array
    {
        $checkedParentIds = [];

        // Group applications by building and validate each building's parent selection
        foreach ($buildingParentIds as $buildingId => $parentId) {
            // Get the parent application: one of the given applications, named by its id
            $parentId = self::applicationIdOrNull($parentId);
            $parentApplication = null;
            if ($parentId !== null) {
                foreach ($applications as $app) {
                    if ((int)$app['id'] === $parentId) {
                        $parentApplication = $app;
                        break;
                    }
                }
            }

            if (!$parentApplication) {
                throw new ParentApplicationChoiceException('Parent application not found');
            }

            // Ensure parent belongs to the correct building
            if ($parentApplication['building_id'] != $buildingId) {
                throw new ParentApplicationChoiceException(
                    "Invalid parent selection: Parent application #{$parentId} belongs to building '{$parentApplication['building_name']}' " .
                    "but was selected as parent for building ID {$buildingId}."
                );
            }

            // Validate that all non-recurring applications in this building would get this parent_id
            foreach ($applications as $app) {
                // Skip recurring applications (they are processed individually)
                if (!empty($app['recurring_info'])) {
                    continue;
                }

                // Skip applications from other buildings
                if ($app['building_id'] != $buildingId) {
                    continue;
                }

                // Skip the parent application itself
                if ($app['id'] == $parentId) {
                    continue;
                }

                // This validation ensures consistency within each building
                // All non-recurring applications in a building should be grouped under the same parent
            }

            $checkedParentIds[$buildingId] = $parentId;
        }

        return $checkedParentIds;
    }

    /**
     * Legacy method - kept for backward compatibility
     * Validate that all applications that will get the same parent_id belong to the same building
     *
     * @param array $applications List of applications
     * @param int $parent_id The parent ID to validate
     * @throws Exception If mixed building applications would be combined
     */
    private function validateBuildingParentIdConstraint(array $applications, int $parent_id): void
    {
        // Get the building_id of the parent application
        $parentApplication = null;
        foreach ($applications as $app) {
            if ($app['id'] == $parent_id) {
                $parentApplication = $app;
                break;
            }
        }

        if (!$parentApplication) {
            throw new Exception("Parent application with ID {$parent_id} not found");
        }

        $parentBuildingId = $parentApplication['building_id'];

        // Check all regular (non-recurring) applications that would get this parent_id
        foreach ($applications as $app) {
            // Skip recurring applications (they are processed individually)
            if (!empty($app['recurring_info'])) {
                continue;
            }

            // Skip the parent application itself
            if ($app['id'] == $parent_id) {
                continue;
            }

            // Check if this application belongs to a different building
            if ($app['building_id'] != $parentBuildingId) {
                throw new Exception(
                    "Cannot combine applications from different buildings. " .
                    "Parent application (#{$parent_id}) is in building '{$parentApplication['building_name']}' " .
                    "but application #{$app['id']} is in building '{$app['building_name']}'. " .
                    "Please select applications from the same building only."
                );
            }
        }
    }
}