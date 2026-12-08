<?php
namespace App\modules\bookingfrontend\repositories;

use App\helpers\OwnerIdentifier;
use App\modules\bookingfrontend\helpers\ApplicationDeactivation;
use App\modules\bookingfrontend\helpers\UserHelper;
use App\modules\bookingfrontend\models\Article;
use App\modules\bookingfrontend\models\User;
use PDO;
use App\Database\Db;
use App\modules\bookingfrontend\models\Application;
use App\modules\booking\models\Document;
use App\modules\bookingfrontend\models\Resource;
use App\modules\bookingfrontend\repositories\ResourceRepository;
use App\modules\bookingfrontend\models\Order;
use App\modules\bookingfrontend\models\OrderLine;
use App\modules\bookingfrontend\models\helper\Date;
use App\modules\booking\services\DocumentService;
use App\modules\booking\repositories\DocumentRepository;
use App\modules\booking\repositories\HospitalityOrderRepository;

class ApplicationRepository
{
    private $db;
    private $articleRepository;
    private $userHelper;
    private $userModel = null;
    private $resourceRepository;

    public function __construct()
    {
        $this->db = Db::getInstance();
        $this->articleRepository = new ArticleRepository();
        $this->userHelper = new UserHelper();
        // Don't initialize User model here - wait until we need it and have valid SSN
        $this->resourceRepository = new ResourceRepository();
    }

    /**
     * Get partial applications for a session
     *
     * @param string $session_id Session ID
     * @return array Array of applications
     */
    public function getPartialApplications(string $session_id): array
    {
        $sql = "SELECT * FROM bb_application
                WHERE status = 'NEWPARTIAL1' AND session_id = :session_id";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([':session_id' => $session_id]);
        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $applications = [];
        foreach ($results as $result)
        {
            $application = new Application($result);
            $application->dates = $this->fetchDates($application->id);
            $application->resources = $this->fetchResources($application->id);
            $application->orders = $this->fetchOrders($application->id);
            $application->articles = $this->fetchArticles($application->id);
            $application->agegroups = $this->fetchAgeGroups($application->id);
            $application->audience = $this->fetchTargetAudience($application->id);
            $application->documents = $this->fetchDocuments($application->id);
            $applications[] = $application->serialize(['user_ssn' => $this->userHelper->ssn]);
        }

        return $applications;
    }

    /**
     * Get applications by SSN
     *
     * @param string $ssn Social security number
     * @return array Array of applications
     */
    public function getApplicationsBySsn(string $ssn): array
    {
        $sql = "SELECT * FROM bb_application
            WHERE customer_ssn = :ssn
            AND status != 'NEWPARTIAL1'
            ORDER BY created DESC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([':ssn' => $ssn]);
        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $applications = [];
        foreach ($results as $result)
        {
            $application = new Application($result);
            $application->dates = $this->fetchDates($application->id);
            $application->resources = $this->fetchResources($application->id);
            $application->orders = $this->fetchOrders($application->id);
            $application->articles = $this->fetchArticles($application->id);
            $application->agegroups = $this->fetchAgeGroups($application->id);
            $application->audience = $this->fetchTargetAudience($application->id);
            $application->documents = $this->fetchDocuments($application->id);
            $applications[] = $application->serialize(['user_ssn' => $this->userHelper->ssn]);
        }

        return $applications;
    }

    /**
     * Get applications by SSN including applications from organizations the user belongs to
     *
     * @param string $ssn Social security number
     * @param bool $includeOrganizations Whether to include organization applications
     * @return array Array of applications
     */
    public function getApplicationsBySsnAndOrganizations(string $ssn, bool $includeOrganizations = false): array
    {
        // Base query for personal applications.
        // Exclude organization applications: even though they now also store the
        // applicant's customer_ssn, they must only surface via the organization
        // branches below (tagged 'organization'), otherwise they would appear twice.
        $sql = "SELECT *, 'personal' as application_type FROM bb_application
            WHERE customer_ssn = :ssn
            AND status != 'NEWPARTIAL1'
            AND (customer_identifier_type IS NULL OR customer_identifier_type != 'organization_number')";

        $params = [':ssn' => $ssn];

        if ($includeOrganizations) {
            // Create User model with the provided SSN to get delegates (same as /user endpoint)
            $tempUserHelper = UserHelper::fromSSN($ssn);
            $tempUserModel = new User($tempUserHelper);
            $organizations = $tempUserModel->delegates ?? [];

            // Filter to only include active delegates
            $organizations = array_filter($organizations, function($org) {
                return !empty($org['active']);
            });

            if (!empty($organizations)) {
                $orgIds = [];
                $orgNumbers = [];

                foreach ($organizations as $org) {
                    if (!empty($org['org_id'])) {
                        $orgIds[] = $org['org_id'];
                    }
                    // Not the '000000000' MinId2 lists for every organisation with an ssn and no number: it names
                    // none of them, so it would list every such organisation's applications (OwnerIdentifier). The
                    // organisation's id above still lists its own.
                    if (!empty($org['organization_number'])
                        && OwnerIdentifier::identifiesOrganization($org['organization_number'])) {
                        $orgNumbers[] = $org['organization_number'];
                    }
                }

                // Add UNION to include organization applications
                if (!empty($orgIds)) {
                    $orgIdsStr = implode(',', $orgIds);
                    $sql .= " UNION SELECT *, 'organization' as application_type FROM bb_application
                        WHERE customer_organization_id IN ({$orgIdsStr})
                        AND status != 'NEWPARTIAL1'";
                }

                // Also include applications by organization number
                if (!empty($orgNumbers)) {
                    $orgNumberPlaceholders = [];
                    foreach ($orgNumbers as $index => $orgNumber) {
                        $placeholder = ":org_number_{$index}";
                        $orgNumberPlaceholders[] = $placeholder;
                        $params[$placeholder] = $orgNumber;
                    }
                    $orgNumbersStr = implode(',', $orgNumberPlaceholders);

                    // No customer_ssn guard here: org applications created by this
                    // user now carry their own customer_ssn, and the personal branch
                    // above already excludes organization applications, so there is
                    // no overlap to dedupe against.
                    $sql .= " UNION SELECT *, 'organization' as application_type FROM bb_application
                        WHERE customer_organization_number IN ({$orgNumbersStr})
                        AND status != 'NEWPARTIAL1'";
                }
            }
        }

        $sql .= " ORDER BY created DESC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $applications = [];
        foreach ($results as $result)
        {
            $application = new Application($result);
            $application->dates = $this->fetchDates($application->id);
            $application->resources = $this->fetchResources($application->id);
            $application->orders = $this->fetchOrders($application->id);
            $application->articles = $this->fetchArticles($application->id);
            $application->agegroups = $this->fetchAgeGroups($application->id);
            $application->audience = $this->fetchTargetAudience($application->id);
            $application->documents = $this->fetchDocuments($application->id);

            // Add metadata about application type
            $serialized = $application->serialize(['user_ssn' => $this->userHelper->ssn]);
            $serialized['application_type'] = $result['application_type'];
            $applications[] = $serialized;
        }

        return $applications;
    }

    /**
     * Get an application by ID
     *
     * @param int $id Application ID
     * @return array|null The application data or null if not found
     */
    public function getApplicationById(int $id): ?array
    {
        $sql = "SELECT * FROM bb_application WHERE id = :id";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([':id' => $id]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return $result ?: null;
    }

    /**
     * Get a full application object with all related data
     *
     * @param int $id Application ID
     * @return Application|null The complete application data or null if not found
     */
    public function getFullApplication(int $id): ?Application
    {
        $result = $this->getApplicationById($id);

        if (!$result)
        {
            return null;
        }

        $application = new Application($result);
		$application->dates = $this->fetchDates($application->id);
		$application->resources = $this->fetchResources($application->id);
		$application->orders = $this->fetchOrders($application->id);
		$application->articles = $this->fetchArticles($application->id);
		$application->agegroups = $this->fetchAgeGroups($application->id);
		$application->audience = $this->fetchTargetAudience($application->id);
		$application->documents = $this->fetchDocuments($application->id);

        return $application;
    }

    /**
     * Delete a partial application
     *
     * @param int $id The application ID
     * @return bool True if deleted successfully
     * @throws \Exception If deletion fails
     */
    public function deletePartial(int $id): bool
    {
        try
        {
            $this->db->beginTransaction();

            // Get the application to check if it's a valid partial application
            $sql = "SELECT * FROM bb_application WHERE id = :id AND status = 'NEWPARTIAL1'";
            $stmt = $this->db->prepare($sql);
            $stmt->execute([':id' => $id]);
            $application = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$application)
            {
                throw new \Exception("Application not found or not a partial application");
            }

            // NOTE: We don't automatically clear blocks here anymore.
            // Blocks should only be cleared when we're sure the booking was successfully recorded
            // or properly rejected in the database. This prevents race conditions where blocks
            // could be prematurely cleared, allowing conflicting bookings.

            // Delete associated data
            $this->deleteAssociatedData($id);

            // Delete the application
            $sql = "DELETE FROM bb_application WHERE id = :id";
            $stmt = $this->db->prepare($sql);
            $stmt->execute([':id' => $id]);

            $this->db->commit();
            return true;
        } catch (\PDOException $e)
        {
            $this->db->rollBack();
            // Log the error
            error_log("Database error: " . $e->getMessage());
            throw new \Exception("An error occurred while deleting the application");
        } catch (\Exception $e)
        {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Delete data associated with an application
     *
     * @param int $application_id The application ID
     */
    private function deleteAssociatedData(int $application_id): void
    {
        // Delete hospitality orders (lines, changelog, documents, then orders)
        $hospitalityOrderRepo = new HospitalityOrderRepository();
        $hospitalityOrderRepo->deleteByApplicationId($application_id);

        // First, delete documents (including physical files)
        $this->deleteApplicationDocuments($application_id);

        // Order matters here due to foreign key constraints
        $tables = [
            'bb_purchase_order_line',
            'bb_purchase_order',
            'bb_application_comment',
            'bb_application_date',
            'bb_application_resource',
            'bb_application_targetaudience',
            'bb_application_agegroup'
        ];

        foreach ($tables as $table)
        {
            $column = $table === 'bb_purchase_order_line' ? 'order_id' : 'application_id';

            if ($table === 'bb_purchase_order_line')
            {
                $sql = "DELETE FROM $table WHERE order_id IN (SELECT id FROM bb_purchase_order WHERE application_id = :application_id)";
            } else
            {
                $sql = "DELETE FROM $table WHERE $column = :application_id";
            }

            $stmt = $this->db->prepare($sql);
            $stmt->execute([':application_id' => $application_id]);
        }
    }

    /**
     * Delete all documents associated with an application
     *
     * @param int $application_id The application ID
     */
    private function deleteApplicationDocuments(int $application_id): void
    {
        // Get all documents for this application
        $sql = "SELECT id FROM bb_document_application WHERE owner_id = :application_id";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([':application_id' => $application_id]);
        $documentIds = $stmt->fetchAll(\PDO::FETCH_COLUMN);

        if (!empty($documentIds)) {
            // Use DocumentService to properly delete each document (files and DB records)
            $documentService = new DocumentService(Document::OWNER_APPLICATION);

            foreach ($documentIds as $documentId) {
                try {
                    $documentService->deleteDocument($documentId);
                } catch (\Exception $e) {
                    // Log error but continue with other documents
                    error_log("Error deleting document {$documentId} for application {$application_id}: " . $e->getMessage());
                }
            }
        }
    }

    /**
     * Save a new partial application or update an existing one
     *
     * @param array $data Application data
     * @return int The application ID
     */
    public function savePartialApplication(array $data): int
    {
        $startedTransaction = false;
        try
        {
            // Check if a transaction is already in progress
            if (!$this->db->inTransaction()) {
                $this->db->beginTransaction();
                $startedTransaction = true;
            }

            // Save main application data
            if (!empty($data['id']))
            {
                $this->updateApplication($data);
                $id = $data['id'];
            } else
            {
                $receipt = $this->insertApplication($data);
                $id = $receipt['id'];
                $this->updateIdString();
            }

            // Save age groups if present
            if (!empty($data['agegroups']))
            {
                $this->saveApplicationAgeGroups($id, $data['agegroups']);
            }

            // Save target audience if present
            if (!empty($data['audience']))
            {
                $this->saveApplicationTargetAudience($id, $data['audience']);
            }

            // The resources go in BEFORE the order: the order's lines are checked against the
            // application's resources (ArticleRepository::isForeignLine), and a new application
            // has none until they are saved. Same transaction as everything below.
            if (!empty($data['resources']))
            {
                $this->saveApplicationResources($id, $data['resources']);
            }

            // Handle purchase order data
            if (!empty($data['purchase_order']['lines']))
            {
                $data['purchase_order']['application_id'] = $id;
                $this->savePurchaseOrder($data['purchase_order']);
            }

            // Process new articles format if present
            if (!empty($data['articles']))
            {
                $this->saveApplicationArticles($id, $data['articles']);
            }
            elseif (!empty($data['id']) && !empty($data['resources']))
            {
                // An update that changes the resources but sends no articles: the lines of the
                // resources that left the application must not stay in its order
                $this->articleRepository->pruneLinesOfRemovedResources($id);
            }

            if (!empty($data['dates']))
            {
                $this->saveApplicationDates($id, $data['dates']);
            }

            // Only commit if we started the transaction
            if ($startedTransaction) {
                $this->db->commit();
            }
            return $id;

        } catch (\Exception $e)
        {
            // Only rollback if we started the transaction
            if ($startedTransaction && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Update ID string (legacy format)
     */
    public function updateIdString(): void
    {
        $sql = "UPDATE bb_application SET id_string = cast(id AS varchar)";
        $stmt = $this->db->prepare($sql);
        $stmt->execute();
    }

    /**
     * Resolve the building name from its id, exactly as stored.
     *
     * The value is returned verbatim: bb_application.building_name is joined back
     * to bb_building.name by name elsewhere, so decoding entities here would break
     * that join. The websocket writer (booking.service.ts) derives it the same way.
     *
     * Deliberately untyped: building_id arrives from client JSON and may be '', a
     * non-numeric string or an array. A ?int hint would raise a TypeError on those
     * -- a 500 on caller-controlled input -- so the value is validated here instead.
     *
     * @param mixed $buildingId
     * @return string|null Null when the id is absent, not numeric, or matches no building
     */
    private function resolveBuildingName($buildingId): ?string
    {
        // Read as the «Deaktiver søknad» guard reads it (a bool is the id PDO stores it as), so the building an
        // application is judged under, the id stored and the name stored are one building (ref #1567)
        $buildingId = ApplicationDeactivation::buildingId($buildingId);
        if ($buildingId === null)
        {
            return null;
        }

        $stmt = $this->db->prepare("SELECT name FROM bb_building WHERE id = :id");
        $stmt->execute([':id' => $buildingId]);
        $name = $stmt->fetchColumn();

        return $name === false ? null : $name;
    }

    /**
     * Resolve the organisation an application belongs to from the organisation register.
     *
     * customer_organization_id/_name are derived here and never taken from the caller as
     * given: the number is what identifies the organisation, the register supplies the id
     * and the name (the client-supplied name is ignored).
     *
     *  - type is not 'organization_number', or there is no number: [null, null]
     *  - exactly one ACTIVE organisation holds the number: that id + its register name
     *  - several ACTIVE organisations hold the number: the caller's id, but only when it is
     *    one of them (with that row's register name), otherwise [null, null]
     *  - none holds it: [null, null]
     *
     * Never throws on caller input and never refuses: an unresolvable organisation is stored
     * as NULL/NULL, which is what the officer side already falls back from (by number).
     *
     * Deliberately untyped: all three values arrive from client JSON and may be of any type.
     *
     * @param mixed $type The customer_identifier_type
     * @param mixed $number The customer_organization_number
     * @param mixed $clientId The customer_organization_id the caller named, if any
     * @return array{0: int|null, 1: string|null} [organisation id, organisation name]
     */
    private function resolveOrganization($type, $number, $clientId): array
    {
        if (is_int($number))
        {
            $number = (string)$number;
        }

        if ($type !== 'organization_number' || !is_string($number) || $number === '')
        {
            return [null, null];
        }

        $stmt = $this->db->prepare(
            "SELECT id, name FROM bb_organization WHERE organization_number = :number AND active = 1 ORDER BY id"
        );
        $stmt->execute([':number' => $number]);
        $matches = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (count($matches) === 1)
        {
            return [(int)$matches[0]['id'], $matches[0]['name']];
        }

        if (count($matches) > 1 && (is_int($clientId) || is_string($clientId)))
        {
            $wantedId = filter_var($clientId, FILTER_VALIDATE_INT);
            if ($wantedId !== false)
            {
                foreach ($matches as $match)
                {
                    if ((int)$match['id'] === $wantedId)
                    {
                        return [$wantedId, $match['name']];
                    }
                }
            }
        }

        return [null, null];
    }

    /**
     * Insert a new application
     *
     * @param array $data Application data
     * @return array Receipt with ID
     */
    private function insertApplication(array $data): array
    {
        // The id/name come from the register by number, not from the client (see resolveOrganization)
        [$organizationId, $organizationName] = $this->resolveOrganization(
            $data['customer_identifier_type'] ?? null,
            $data['customer_organization_number'] ?? null,
            $data['customer_organization_id'] ?? null
        );

        $sql = "INSERT INTO bb_application (
        status, session_id, building_name,building_id,
        activity_id, contact_name, contact_email, contact_phone,
        responsible_street, responsible_zip_code, responsible_city,
        customer_identifier_type, customer_organization_number,
        customer_organization_id, customer_organization_name,
        created, modified, secret, owner_id, name, organizer, recurring_info,
        homepage, description, equipment
    ) VALUES (
        :status, :session_id, :building_name, :building_id,
        :activity_id, :contact_name, :contact_email, :contact_phone,
        :responsible_street, :responsible_zip_code, :responsible_city,
        :customer_identifier_type, :customer_organization_number,
        :customer_organization_id, :customer_organization_name,
        NOW(), NOW(), :secret, :owner_id, :name, :organizer, :recurring_info,
        :homepage, :description, :equipment
    )";

        $params = [
            ':status' => $data['status'],
            ':session_id' => $data['session_id'],
            // Derived from building_id only. The client-supplied building_name is never
            // stored: it reaches get_tilsyn_email(), which interpolates it into SQL by
            // name. An unresolvable building yields '' rather than the caller's string.
            ':building_name' => $this->resolveBuildingName($data['building_id'] ?? null) ?? '',
            ':building_id' => $data['building_id'] ?? null,
            ':activity_id' => $data['activity_id'] ?? null,
            ':contact_name' => $data['contact_name'],
            ':contact_email' => $data['contact_email'],
            ':contact_phone' => $data['contact_phone'],
            ':responsible_street' => $data['responsible_street'],
            ':responsible_zip_code' => $data['responsible_zip_code'],
            ':responsible_city' => $data['responsible_city'],
            ':customer_identifier_type' => $data['customer_identifier_type'],
            ':customer_organization_number' => $data['customer_organization_number'],
            ':customer_organization_id' => $organizationId,
            ':customer_organization_name' => $organizationName,
            ':secret' => $this->generateSecret(),
            ':owner_id' => $data['owner_id'],
            ':name' => $data['name'] ?? '',
            ':organizer' => $data['organizer'] ?? '',
            ':recurring_info' => $data['recurring_info'] ?? null,
            ':homepage' => $data['homepage'] ?? null,
            ':description' => $data['description'] ?? null,
            ':equipment' => $data['equipment'] ?? null
        ];

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return ['id' => $this->db->lastInsertId()];
    }

    /**
     * Update an existing application
     */
    private function updateApplication(array $data): void
    {
        // Only touch building_name when it can be derived from a building_id. An update
        // that carries no building_id must not blank a name that is already stored --
        // for those rows the stored name is the only record of which building it is.
        //
        // INVARIANT -- resolve ONCE, reuse the variable. The SET clause below and the
        // parameter bind further down test $derivedBuildingName with exact complements
        // (=== null / !== null), which is the only reason they cannot disagree. Calling
        // resolveBuildingName() again at either site would issue a second query, and a
        // building deleted between the two would leave the clause present with no bind
        // bound: a hard SQLSTATE, on the null path only, invisible in review.
        $derivedBuildingName = $this->resolveBuildingName($data['building_id'] ?? null);
        $buildingNameClause = $derivedBuildingName === null ? '' : 'building_name = :building_name,';

        // The id/name come from the register by number, not from the client (see resolveOrganization)
        [$organizationId, $organizationName] = $this->resolveOrganization(
            $data['customer_identifier_type'] ?? null,
            $data['customer_organization_number'] ?? null,
            $data['customer_organization_id'] ?? null
        );

        $sql = "UPDATE bb_application SET
        {$buildingNameClause}
        building_id = :building_id,
        activity_id = :activity_id,
        contact_name = :contact_name,
        contact_email = :contact_email,
        contact_phone = :contact_phone,
        responsible_street = :responsible_street,
        responsible_zip_code = :responsible_zip_code,
        responsible_city = :responsible_city,
        customer_identifier_type = :customer_identifier_type,
        customer_organization_number = :customer_organization_number,
        customer_organization_id = :customer_organization_id,
        customer_organization_name = :customer_organization_name,
        name = :name,
        organizer = :organizer,
        recurring_info = :recurring_info,
        homepage = :homepage,
        description = :description,
        equipment = :equipment,
        modified = NOW()
        WHERE id = :id AND session_id = :session_id";

        $params = [
            ':id' => $data['id'],
            ':session_id' => $data['session_id'],
            ':building_id' => $data['building_id'] ?? null,
            ':activity_id' => $data['activity_id'] ?? null,
            ':contact_name' => $data['contact_name'],
            ':contact_email' => $data['contact_email'],
            ':contact_phone' => $data['contact_phone'],
            ':responsible_street' => $data['responsible_street'],
            ':responsible_zip_code' => $data['responsible_zip_code'],
            ':responsible_city' => $data['responsible_city'],
            ':customer_identifier_type' => $data['customer_identifier_type'],
            ':customer_organization_number' => $data['customer_organization_number'],
            ':customer_organization_id' => $organizationId,
            ':customer_organization_name' => $organizationName,
            ':organizer' => $data['organizer'] ?? '',
            ':name' => $data['name'] ?? '',
            ':recurring_info' => $data['recurring_info'] ?? null,
            ':homepage' => $data['homepage'] ?? null,
            ':description' => $data['description'] ?? null,
            ':equipment' => $data['equipment'] ?? null
        ];

        if ($derivedBuildingName !== null)
        {
            $params[':building_name'] = $derivedBuildingName;
        }

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
    }

    /**
     * Lock an application's row for the rest of the open transaction and say whether it is in the cart (stored status
     * NEWPARTIAL1). False for any other status and for no such row. While the lock is held a checkout that changes the
     * status waits, and a status that is already changed is read here (READ COMMITTED re-reads a row it waited for).
     */
    public function lockApplicationInCart(int $id): bool
    {
        $stmt = $this->db->prepare("SELECT status FROM bb_application WHERE id = :id FOR UPDATE");
        $stmt->execute([':id' => $id]);

        return $stmt->fetchColumn() === 'NEWPARTIAL1';
    }

    /**
     * Update application main data with partial update
     *
     * @param array $data The data to update
     * @param int|null $id Optional ID parameter. If not provided, uses ID from data array
     */
    public function patchApplicationMainData(array $data, ?int $id = null): void
    {
        // Use provided ID if available, otherwise fall back to data['id']
        $applicationId = $id ?? $data['id'];
        if (!$applicationId)
        {
            throw new \Exception("No application ID provided");
        }

        // A patch that names any of the organisation fields gets the id/name re-derived from the
        // register by number (see resolveOrganization); a patch that names none leaves them alone.
        // A patch is partial, so what it does not carry is read from the stored row.
        $organizationFields = [
            'customer_identifier_type', 'customer_organization_number',
            'customer_organization_name', 'customer_organization_id'
        ];
        if (array_intersect($organizationFields, array_keys($data)))
        {
            $stmt = $this->db->prepare(
                "SELECT customer_identifier_type, customer_organization_number, customer_organization_id
                FROM bb_application WHERE id = :id"
            );
            $stmt->execute([':id' => $applicationId]);
            $stored = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

            [$organizationId, $organizationName] = $this->resolveOrganization(
                array_key_exists('customer_identifier_type', $data)
                    ? $data['customer_identifier_type'] : ($stored['customer_identifier_type'] ?? null),
                array_key_exists('customer_organization_number', $data)
                    ? $data['customer_organization_number'] : ($stored['customer_organization_number'] ?? null),
                array_key_exists('customer_organization_id', $data)
                    ? $data['customer_organization_id'] : ($stored['customer_organization_id'] ?? null)
            );
            $data['customer_organization_id'] = $organizationId;
            $data['customer_organization_name'] = $organizationName;
        }

        // Build dynamic UPDATE query based on provided fields
        $updateFields = [];
        $params = [':id' => $applicationId];

        // List of allowed fields to update
        $allowedFields = [
            'status', 'name', 'contact_name', 'contact_email', 'contact_phone',
            'responsible_street', 'responsible_zip_code', 'responsible_city',
            'customer_identifier_type', 'customer_organization_number',
            'customer_organization_name', 'customer_organization_id', 'description', 'equipment', 'organizer', 'parent_id', 'customer_ssn',
            'session_id', 'recurring_info'
        ];

        foreach ($data as $field => $value)
        {
            if ($field !== 'id' && in_array($field, $allowedFields))
            {
                $updateFields[] = "$field = :$field";
                $params[":$field"] = $value;
            }
        }

        // Add modified timestamp
        $updateFields[] = "modified = NOW()";

        $sql = "UPDATE bb_application SET " . implode(', ', $updateFields) .
            " WHERE id = :id";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        if ($stmt->rowCount() === 0)
        {
            throw new \Exception("Application not found or no changes made");
        }
    }

    /**
     * Patch application dates - update existing dates and create new ones
     */
    public function patchApplicationDates(int $applicationId, array $dates): void
    {
        // Get existing dates
        $sql = "SELECT id, from_, to_ FROM bb_application_date WHERE application_id = :application_id";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([':application_id' => $applicationId]);
        $existingDates = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $existingDatesById = array_column($existingDates, null, 'id');

        // Prepare statements
        $updateStmt = $this->db->prepare(
            "UPDATE bb_application_date SET from_ = :from_, to_ = :to_
            WHERE id = :id AND application_id = :application_id"
        );

        $insertStmt = $this->db->prepare(
            "INSERT INTO bb_application_date (application_id, from_, to_)
            VALUES (:application_id, :from_, :to_)"
        );

        foreach ($dates as $date)
        {
            // Format dates properly for database
            $from = $this->formatDateForDatabase($date['from_']);
            $to = $this->formatDateForDatabase($date['to_']);

            if (isset($date['id']))
            {
                // Update existing date if it exists
                if (isset($existingDatesById[$date['id']]))
                {
                    $updateStmt->execute([
                        ':id' => $date['id'],
                        ':application_id' => $applicationId,
                        ':from_' => $from,
                        ':to_' => $to
                    ]);
                }
            } else
            {
                // Create new date
                $insertStmt->execute([
                    ':application_id' => $applicationId,
                    ':from_' => $from,
                    ':to_' => $to
                ]);
            }
        }

        $this->syncApplicationFromDate($applicationId);
    }

    /**
     * Save application resources
     */
    public function saveApplicationResources(int $applicationId, array $resources): void
    {
        // First delete existing resources
        $sql = "DELETE FROM bb_application_resource WHERE application_id = :application_id";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([':application_id' => $applicationId]);

        // Then insert new ones
        $sql = "INSERT INTO bb_application_resource (application_id, resource_id)
            VALUES (:application_id, :resource_id)";
        $stmt = $this->db->prepare($sql);

        foreach ($resources as $resourceId)
        {
            $stmt->execute([
                ':application_id' => $applicationId,
                ':resource_id' => $resourceId
            ]);
        }
    }

    /**
     * Save application dates
     */
    public function saveApplicationDates(int $applicationId, array $dates): void
    {
        // First delete existing dates
        $sql = "DELETE FROM bb_application_date WHERE application_id = :application_id";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([':application_id' => $applicationId]);

        // Then insert new ones
        $sql = "INSERT INTO bb_application_date (application_id, from_, to_)
            VALUES (:application_id, :from_, :to_)";
        $stmt = $this->db->prepare($sql);

        foreach ($dates as $date)
        {
            $stmt->execute([
                ':application_id' => $applicationId,
                ':from_' => $this->formatDateForDatabase($date['from_']),
                ':to_' => $this->formatDateForDatabase($date['to_'])
            ]);
        }

        $this->syncApplicationFromDate($applicationId);
    }

    /**
     * Save application age groups
     */
    public function saveApplicationAgeGroups(int $application_id, array $agegroups): void
    {
        try
        {
            // Delete existing age groups
            $sql = "DELETE FROM bb_application_agegroup WHERE application_id = :application_id";
            $stmt = $this->db->prepare($sql);
            $stmt->execute([':application_id' => $application_id]);

            // Insert new age groups
            $sql = "INSERT INTO bb_application_agegroup
                    (application_id, agegroup_id, male, female)
                    VALUES (:application_id, :agegroup_id, :male, :female)";
            $stmt = $this->db->prepare($sql);

            foreach ($agegroups as $agegroup)
            {
                $stmt->execute([
                    ':application_id' => $application_id,
                    ':agegroup_id' => $agegroup['agegroup_id'],
                    ':male' => $agegroup['male'],
                    ':female' => $agegroup['female']
                ]);
            }
        } catch (\Exception $e)
        {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Save application target audience
     */
    public function saveApplicationTargetAudience(int $application_id, array $audience_ids): void
    {
        try
        {
            // Delete existing target audience
            $sql = "DELETE FROM bb_application_targetaudience
                    WHERE application_id = :application_id";
            $stmt = $this->db->prepare($sql);
            $stmt->execute([':application_id' => $application_id]);

            // Insert new target audience
            $sql = "INSERT INTO bb_application_targetaudience
                    (application_id, targetaudience_id)
                    VALUES (:application_id, :targetaudience_id)";
            $stmt = $this->db->prepare($sql);

            foreach ($audience_ids as $audience_id)
            {
                $stmt->execute([
                    ':application_id' => $application_id,
                    ':targetaudience_id' => $audience_id
                ]);
            }
        } catch (\Exception $e)
        {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Save articles for an application using the new ArticleOrder format
     *
     * @param int $applicationId The application ID
     * @param array $articles Array of ArticleOrder objects with id, quantity, and parent_id
     */
    public function saveApplicationArticles(int $applicationId, array $articles): void
    {
        $this->articleRepository->saveArticlesForApplication($applicationId, $articles);
    }



    /**
     * Save purchase order
     */
    private function savePurchaseOrder(array $purchaseOrder): void
    {
        $sql = "INSERT INTO bb_purchase_order (
            application_id, status, customer_id
        ) VALUES (
            :application_id, :status, :customer_id
        )";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':application_id' => $purchaseOrder['application_id'],
            ':status' => $purchaseOrder['status'] ?? 0,
            ':customer_id' => $purchaseOrder['customer_id'] ?? -1
        ]);

        $orderId = $this->db->lastInsertId();

        // Save order lines using the ArticleRepository
        if (!empty($purchaseOrder['lines'])) {
            $articles = [];
            foreach ($purchaseOrder['lines'] as $line) {
                $articles[] = [
                    'id' => $line['article_mapping_id'],
                    'quantity' => $line['quantity'],
                    'parent_id' => $line['parent_mapping_id'] ?? null
                ];
            }

            // Use the ArticleRepository to save the lines
            $this->articleRepository->saveArticlesForApplication($purchaseOrder['application_id'], $articles);
        }
    }

    /**
     * Fetch dates for an application
     *
     * @param int $application_id The application ID
     * @return array Array of date data
     */
    public function fetchDates(int $application_id): array
    {
        $sql = "SELECT * FROM bb_application_date WHERE application_id = :application_id ORDER BY from_";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([':application_id' => $application_id]);
        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(function ($dateData)
        {
            return (new Date($dateData))->serialize();
        }, $results);
    }

    /**
     * Fetch resources for an application
     *
     * @param int $application_id The application ID
     * @return array Array of resource data
     */
    public function fetchResources(int $application_id): array
    {
        $sql = "SELECT r.*, br.building_id
            FROM bb_resource r
            JOIN bb_application_resource ar ON r.id = ar.resource_id
            LEFT JOIN bb_building_resource br ON r.id = br.resource_id
            WHERE ar.application_id = :application_id";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([':application_id' => $application_id]);
        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return $this->resourceRepository->createAndSerialize($results);
    }

    /**
     * Deactivate the schedule entities (events/allocations/bookings) created from an
     * application. Used when an approved application is cancelled/withdrawn, so the
     * linked entries disappear from the calendar (queries filter on active = 1).
     *
     * @param int $application_id The application ID
     * @return array Affected entities as [['type' => string, 'id' => int, 'from_' => string, 'to_' => string], ...]
     */
    public function deactivateAssociatedEntities(int $application_id): array
    {
        // bb_application_association is a view over bb_booking/bb_allocation/bb_event
        $sql = "SELECT type, id, from_, to_ FROM bb_application_association
            WHERE application_id = :application_id AND active = 1";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([':application_id' => $application_id]);
        $associations = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $tableByType = [
            'event' => 'bb_event',
            'allocation' => 'bb_allocation',
            'booking' => 'bb_booking',
        ];

        $affected = [];
        foreach ($associations as $association) {
            $table = $tableByType[$association['type']] ?? null;
            if ($table === null) {
                continue;
            }
            $update = $this->db->prepare("UPDATE {$table} SET active = 0 WHERE id = :id");
            $update->execute([':id' => (int)$association['id']]);
            $affected[] = $association;
        }

        return $affected;
    }

    /**
     * Fetch orders for an application
     *
     * @param int $application_id The application ID
     * @return array Array of order data
     */
    public function fetchOrders(int $application_id): array
    {
        // `tax_percent` is the VAT % of the line's stored tax_code (fm_ecomva.percent_), for labelling the
        // VAT. It is NULL when the code has no fm_ecomva row: a reader must not take that for 0 %. The join is
        // on the table's primary key, so it never changes the number of lines, and nothing here is written.
        $sql = "SELECT po.*, pol.*, am.unit, am.article_cat_id, ev.percent_ AS tax_percent,
                CASE WHEN r.name IS NULL THEN s.name ELSE r.name END AS name
                FROM bb_purchase_order po
                JOIN bb_purchase_order_line pol ON po.id = pol.order_id
                JOIN bb_article_mapping am ON pol.article_mapping_id = am.id
                LEFT JOIN bb_service s ON (am.article_id = s.id AND am.article_cat_id = 2)
                LEFT JOIN bb_resource r ON (am.article_id = r.id AND am.article_cat_id = 1)
                LEFT JOIN fm_ecomva ev ON ev.id = pol.tax_code
                WHERE po.cancelled IS NULL AND po.application_id = :application_id
                ORDER BY pol.id";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([':application_id' => $application_id]);
        $results = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        $orders = [];
        foreach ($results as $row)
        {
            $order_id = $row['id'];
            if (!isset($orders[$order_id]))
            {
                $orders[$order_id] = new Order([
                    'order_id' => $order_id,
                    'sum' => 0,
                    'lines' => []
                ]);
            }

            $line = new OrderLine($row);
            $orders[$order_id]->lines[] = $line;
            $orders[$order_id]->sum += $line->amount + $line->tax;
        }

        return array_map(function ($order)
        {
            return $order->serialize();
        }, array_values($orders));
    }

    /**
     * Fetch articles for an application in ArticleOrder format
     *
     * @param int $application_id The application ID
     * @return array Array of articles in ArticleOrder format
     */
    public function fetchArticles(int $application_id): array
    {
        return $this->articleRepository->fetchArticlesForApplication($application_id);
    }

    /**
     * Fetch age groups for an application
     *
     * @param int $application_id The application ID
     * @return array Array of age group data
     */
    public function fetchAgeGroups(int $application_id): array
    {
        $sql = "SELECT ag.*, aag.male, aag.female
                FROM bb_application_agegroup aag
                JOIN bb_agegroup ag ON aag.agegroup_id = ag.id
                WHERE aag.application_id = :application_id
                ORDER BY ag.sort";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([':application_id' => $application_id]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Fetch target audience for an application
     *
     * @param int $application_id The application ID
     * @return array Array of target audience IDs
     */
    public function fetchTargetAudience(int $application_id): array
    {
        $sql = "SELECT ta.id
                FROM bb_application_targetaudience ata
                JOIN bb_targetaudience ta ON ata.targetaudience_id = ta.id
                WHERE ata.application_id = :application_id
                ORDER BY ta.sort";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([':application_id' => $application_id]);
        return array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'id');
    }

    /**
     * Fetch documents for an application
     *
     * @param int $application_id The application ID
     * @return array Array of document data
     */
    public function fetchDocuments(int $application_id): array
    {
        $documentRepository = new DocumentRepository(Document::OWNER_APPLICATION);
        $documents = $documentRepository->getDocumentsForOwner($application_id);

        return array_map(function($document) {
            return $document->serialize();
        }, $documents);
    }

    /**
     * Generate a random secret
     *
     * @param int $length Length of the secret
     * @return string Generated secret
     */
    private function generateSecret(int $length = 16): string
    {
        return bin2hex(random_bytes($length));
    }

    /**
     * Update bb_application.from_ to the earliest date the application covers.
     *
     * For a plain application that is its own dates. For a combined application the
     * value spans the parent AND its active children, so a child's earlier date has
     * to reach the parent -- taking MIN over the row's own dates alone would leave a
     * combined parent reporting a start it does not actually have.
     *
     * Two statements, because either end of the relation can be the row that just
     * changed: the first re-derives THIS row (as a parent, if it is one), the second
     * re-derives its parent (if it is a child). The second is a no-op for every row
     * whose parent_id is NULL or equal to its own id, and for a parent that is no longer
     * in the cart: a child in the cart never writes into a submitted application
     * (operator ruling 2026-11-25), whatever its parent_id says.
     */
    public function syncApplicationFromDate(int $applicationId): void
    {
        $sql = "UPDATE bb_application SET from_ = (
            SELECT MIN(all_dates.from_) FROM (
                SELECT d.from_ FROM bb_application_date d WHERE d.application_id = :app_id
                UNION ALL
                SELECT cd.from_
                  FROM bb_application c
                  JOIN bb_application_date cd ON cd.application_id = c.id
                 WHERE c.parent_id = :app_id_children
                   AND c.id != c.parent_id
                   AND c.active = 1
            ) all_dates
        ) WHERE id = :id";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':app_id' => $applicationId,
            ':app_id_children' => $applicationId,
            ':id' => $applicationId
        ]);

        $sql = "UPDATE bb_application SET from_ = (
            SELECT MIN(all_dates.from_) FROM (
                SELECT d.from_ FROM bb_application_date d WHERE d.application_id = bb_application.id
                UNION ALL
                SELECT cd.from_
                  FROM bb_application c
                  JOIN bb_application_date cd ON cd.application_id = c.id
                 WHERE c.parent_id = bb_application.id
                   AND c.id != c.parent_id
                   AND c.active = 1
            ) all_dates
        )
        WHERE id = (
            SELECT parent_id FROM bb_application
             WHERE id = :app_id AND parent_id IS NOT NULL AND parent_id != id
        )
        AND status = 'NEWPARTIAL1'";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([':app_id' => $applicationId]);
    }

    /**
     * Helper method to ensure consistent date formatting with Oslo timezone
     *
     * @param string $dateString The date string to format
     * @return string Formatted date for database
     */
    private function formatDateForDatabase(string $dateString): string
    {
        if (strpos($dateString, 'T') !== false)
        {
            // Create a DateTime object with the UTC timezone
            $utcDate = new \DateTime($dateString, new \DateTimeZone('UTC'));

            // Convert to Oslo timezone
            $osloTz = new \DateTimeZone('Europe/Oslo');
            $utcDate->setTimezone($osloTz);

            // Format for MySQL
            $formatted = $utcDate->format('Y-m-d H:i:s');
            error_log("ApplicationRepository: formatDateForDatabase - Input: {$dateString}, Output: {$formatted}");
            return $formatted;
        }
        error_log("ApplicationRepository: formatDateForDatabase - Input (no conversion): {$dateString}");
        return $dateString; // Already in correct format
    }

    /**
     * Check for collisions between applications
     *
     * @param array $resources Array of resource IDs
     * @param string $from_ Start time
     * @param string $to_ End time
     * @param string|null $session_id Current session ID
     * @return bool True if collision found, false otherwise
     */
    public function checkCollision(array $resources, string $from_, string $to_, ?string $session_id = null): bool
    {
        $filter_block = '';
        if ($session_id)
        {
            $filter_block = " AND session_id != '{$session_id}'";
        }

        $rids = join(',', array_map("intval", $resources));
        $sql = "SELECT bb_block.id, 'block' as type
                  FROM bb_block
                  WHERE  bb_block.resource_id in ($rids)
                  AND ((bb_block.from_ <= '$from_' AND bb_block.to_ > '$from_')
                  OR (bb_block.from_ >= '$from_' AND bb_block.to_ <= '$to_')
                  OR (bb_block.from_ < '$to_' AND bb_block.to_ >= '$to_')) AND active = 1 {$filter_block}
                  UNION
                  SELECT ba.id, 'allocation' as type
                  FROM bb_allocation ba, bb_allocation_resource bar
                  WHERE active = 1
                  AND ba.id = bar.allocation_id
                  AND bar.resource_id in ($rids)
                  AND ((ba.from_ <= '$from_' AND ba.to_ > '$from_')
                  OR (ba.from_ >= '$from_' AND ba.to_ <= '$to_')
                  OR (ba.from_ < '$to_' AND ba.to_ >= '$to_'))
                  UNION
                  SELECT be.id, 'event' as type
                  FROM bb_event be, bb_event_resource ber
                  WHERE active = 1
                  AND be.id = ber.event_id
                  AND ber.resource_id in ($rids)
                  AND ((be.from_ <= '$from_' AND be.to_ > '$from_')
                  OR (be.from_ >= '$from_' AND be.to_ <= '$to_')
                  OR (be.from_ < '$to_' AND be.to_ >= '$to_'))";

        $stmt = $this->db->prepare($sql);
        $stmt->execute();
        $result = $stmt->fetch();

        return (bool)$result;
    }

    /**
     * Enhanced collision checking with debugging information
     *
     * @param array $resources Array of resource IDs
     * @param string $from Start time
     * @param string $to End time
     * @param string|null $session_id Current session ID
     * @return array Debug information with collision result
     */
    public function checkCollisionWithDebug(array $resources, string $from, string $to, ?string $session_id = null): array
    {
        $resourceIds = [];
        foreach ($resources as $resource) {
            if (is_array($resource) && isset($resource['id'])) {
                $resourceIds[] = (int)$resource['id'];
            } else {
                $resourceIds[] = (int)$resource;
            }
        }

        // Use the check_collision function logic
        $hasCollision = $this->checkCollision($resourceIds, $from, $to, $session_id);

        // Debug information to return
        return [
            'has_collision' => $hasCollision,
            'from' => $from,
            'to' => $to,
            'resource_ids' => $resources,
            'session_id' => $session_id
        ];
    }

    /**
     * Check if a block exists for a session and resource
     *
     * @param string $session_id The session ID
     * @param int $resource_id The resource ID
     * @param string $from Start datetime
     * @param string $to End datetime
     * @return bool True if block exists
     */
    public function checkBlockExists(string $session_id, int $resource_id, string $from, string $to): bool
    {
        $sql = "SELECT 1 FROM bb_block
            WHERE active = 1
            AND session_id = :session_id
            AND resource_id = :resource_id
            AND from_ = :from
            AND to_ = :to
            LIMIT 1";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':session_id' => $session_id,
            ':resource_id' => $resource_id,
            ':from' => $from,
            ':to' => $to
        ]);

        return (bool)$stmt->fetch();
    }

    /**
     * Create a block for a timeslot
     *
     * @param string $session_id The session ID
     * @param int $resource_id The resource ID
     * @param string $from Start datetime
     * @param string $to End datetime
     * @return bool True if block was created
     */
    public function createBlock(string $session_id, int $resource_id, string $from, string $to): bool
    {
        try
        {
            // Check if block already exists
            if ($this->checkBlockExists($session_id, $resource_id, $from, $to))
            {
                return true;
            }

            // Create new block
            $sql = "INSERT INTO bb_block (session_id, resource_id, from_, to_, active)
                VALUES (:session_id, :resource_id, :from, :to, 1)";

            $stmt = $this->db->prepare($sql);
            $stmt->execute([
                ':session_id' => $session_id,
                ':resource_id' => $resource_id,
                ':from' => $from,
                ':to' => $to
            ]);

            return true;
        } catch (\Exception $e)
        {
            error_log("Error creating block: " . $e->getMessage());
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
}