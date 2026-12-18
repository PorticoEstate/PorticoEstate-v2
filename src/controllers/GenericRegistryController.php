<?php

namespace App\controllers;

use App\models\GenericRegistry;
use App\modules\phpgwapi\security\Acl;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpBadRequestException;
use Slim\Exception\HttpNotFoundException;
use Sanitizer;


/**
 * Generic Registry Controller
 * Handles CRUD operations for multiple registry types through a single controller
 * Can be used by any module that implements GenericRegistry
 * Similar to property_uigeneric but modernized with Slim 4 and BaseModel
 * 
 * @OA\Tag(
 *     name="Generic Registry",
 *     description="Generic registry operations for all modules (property, booking, rental, admin)"
 * )
 * 
 * @OA\Schema(
 *     schema="RegistryItem",
 *     type="object",
 *     description="Registry item with dynamic fields based on registry type configuration. Only the 'id' field is guaranteed to be present.",
 *     @OA\Property(property="id", type="integer", description="Registry item ID (always present)"),
 *     @OA\AdditionalProperties(
 *         description="Additional fields are defined per registry type. See /registry/{type}/schema endpoint for specific field definitions.",
 *         anyOf={
 *             @OA\Schema(type="string"),
 *             @OA\Schema(type="integer"),
 *             @OA\Schema(type="number"),
 *             @OA\Schema(type="boolean"),
 *             @OA\Schema(type="null")
 *         }
 *     )
 * )
 * 
 * @OA\Schema(
 *     schema="RegistryType",
 *     type="object",
 *     @OA\Property(property="type", type="string", description="Registry type key"),
 *     @OA\Property(property="name", type="string", description="Human readable name"),
 *     @OA\Property(property="table", type="string", description="Database table name"),
 *     @OA\Property(property="acl_location", type="string", description="ACL location string"),
 *     @OA\Property(property="fields", type="array", @OA\Items(type="object"), description="Field definitions")
 * )
 * 
 * @OA\Schema(
 *     schema="RegistryListResponse",
 *     type="object",
 *     @OA\Property(property="success", type="boolean"),
 *     @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/RegistryItem")),
 *     @OA\Property(property="total", type="integer", description="Total number of items"),
 *     @OA\Property(property="start", type="integer", description="Starting offset"),
 *     @OA\Property(property="limit", type="integer", description="Items per page"),
 *     @OA\Property(property="registry_type", type="string", description="Registry type"),
 *     @OA\Property(property="registry_name", type="string", description="Registry display name")
 * )
 * 
 * @OA\Schema(
 *     schema="RegistryItemResponse",
 *     type="object",
 *     @OA\Property(property="success", type="boolean"),
 *     @OA\Property(property="data", ref="#/components/schemas/RegistryItem"),
 *     @OA\Property(property="registry_type", type="string"),
 *     @OA\Property(property="registry_name", type="string")
 * )
 * 
 * @OA\Schema(
 *     schema="RegistryTypesResponse",
 *     type="object",
 *     @OA\Property(property="success", type="boolean"),
 *     @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/RegistryType"))
 * )
 * 
 * @OA\Schema(
 *     schema="ErrorResponse",
 *     type="object",
 *     @OA\Property(property="success", type="boolean", example=false),
 *     @OA\Property(property="message", type="string", description="Error message"),
 *     @OA\Property(property="errors", type="array", @OA\Items(type="string"), description="Validation errors (if applicable)")
 * )
 */
class GenericRegistryController
{
	/**
	 * The GenericRegistry class to use for this controller instance
	 * Should be set by the module that uses this controller
	 */
	protected string $registryClass;
	/**
	 * ACL instance for permission checks (lazy-loaded)
	 */
	protected ?Acl $acl = null;

	/**
	 * Constructor
	 */
	public function __construct(?string $registryClass = null)
	{
		if ($registryClass && class_exists($registryClass))
		{
			$this->registryClass = $registryClass;
		}
		// ACL will be initialized lazily when first needed
	}

	/**
	 * Get ACL instance (lazy-loaded)
	 */
	private function getAcl(): Acl
	{
		if ($this->acl === null) {
			$this->acl = Acl::getInstance();
		}
		return $this->acl;
	}

	/**
	 * Set the registry class to use
	 */
	public function setRegistryClass(string $registryClass): void
	{
		if (!class_exists($registryClass))
		{
			throw new \InvalidArgumentException("Registry class {$registryClass} does not exist");
		}

		if (!is_subclass_of($registryClass, GenericRegistry::class))
		{
			throw new \InvalidArgumentException("Registry class {$registryClass} must extend GenericRegistry");
		}

		$this->registryClass = $registryClass;
	}

	/**
	 * Get the registry class, with fallback detection
	 */
	protected function getRegistryClass(Request $request): string
	{
		if (isset($this->registryClass))
		{
			return $this->registryClass;
		}

		// Try to detect from route or headers
		$module = $this->detectModuleFromRequest($request);
		if ($module)
		{
			$registryClass = "App\\modules\\{$module}\\models\\" . ucfirst($module) . "GenericRegistry";
			if (class_exists($registryClass))
			{
				return $registryClass;
			}
		}

		throw new \RuntimeException("No registry class configured and unable to auto-detect");
	}

	/**
	 * Detect module from request (can be overridden by specific implementations)
	 */
	protected function detectModuleFromRequest(Request $request): ?string
	{
		// Detect from /{module}/registry pattern at the start of path
		// Matches: /property/registry, /booking/registry, etc.
		$path = $request->getUri()->getPath();
		if (preg_match('/^\/([^\/]+)\/registry/', $path, $matches))
		{
			$module = $matches[1];
			// Only return if it's a known module
			if (in_array($module, ['property', 'booking', 'rental', 'admin']))
			{
				return $module;
			}
		}

		// Try to detect from custom header as fallback
		$moduleHeader = $request->getHeaderLine('X-Module');
		if ($moduleHeader)
		{
			return $moduleHeader;
		}

		return null;
	}

	/**
	 * Get list of items for a registry type
	 * GET /{module}/registry/{type}
	 * 
	 * @OA\Get(
	 *     path="/{module}/registry/{type}",
	 *     summary="Get paginated list of registry items",
	 *     description="Retrieve a list of registry items with pagination, filtering, and sorting",
	 *     tags={"Generic Registry"},
	 *     @OA\Parameter(
	 *         name="module",
	 *         in="path",
	 *         required=true,
	 *         description="Module name (property, booking, rental, admin)",
	 *         @OA\Schema(type="string", enum={"property", "booking", "rental", "admin"})
	 *     ),
	 *     @OA\Parameter(
	 *         name="type",
	 *         in="path",
	 *         required=true,
	 *         description="Registry type (e.g., building, office, category)",
	 *         @OA\Schema(type="string")
	 *     ),
	 *     @OA\Parameter(
	 *         name="start",
	 *         in="query",
	 *         description="Starting offset for pagination",
	 *         @OA\Schema(type="integer", default=0)
	 *     ),
	 *     @OA\Parameter(
	 *         name="limit",
	 *         in="query",
	 *         description="Number of items per page",
	 *         @OA\Schema(type="integer", default=50, maximum=100)
	 *     ),
	 *     @OA\Parameter(
	 *         name="query",
	 *         in="query",
	 *         description="Search query for item names",
	 *         @OA\Schema(type="string")
	 *     ),
	 *     @OA\Parameter(
	 *         name="sort",
	 *         in="query",
	 *         description="Sort field",
	 *         @OA\Schema(type="string", default="id")
	 *     ),
	 *     @OA\Parameter(
	 *         name="dir",
	 *         in="query",
	 *         description="Sort direction",
	 *         @OA\Schema(type="string", enum={"ASC", "DESC"}, default="ASC")
	 *     ),
	 *     @OA\Parameter(
	 *         name="{field_name}",
	 *         in="query",
	 *         description="Filter by any field marked as filterable in the registry configuration. Use /registry/{type}/schema to see available filter fields.",
	 *         @OA\Schema(
	 *             anyOf={
	 *                 @OA\Schema(type="string"),
	 *                 @OA\Schema(type="integer"),
	 *                 @OA\Schema(type="number")
	 *             }
	 *         )
	 *     ),
	 *     @OA\Response(
	 *         response=200,
	 *         description="Success",
	 *         @OA\JsonContent(ref="#/components/schemas/RegistryListResponse")
	 *     ),
	 *     @OA\Response(
	 *         response=400,
	 *         description="Bad request - invalid parameters",
	 *         @OA\JsonContent(ref="#/components/schemas/ErrorResponse")
	 *     ),
	 *     @OA\Response(
	 *         response=404,
	 *         description="Registry type not found",
	 *         @OA\JsonContent(ref="#/components/schemas/ErrorResponse")
	 *     )
	 * )
	 */
	public function index(Request $request, Response $response, array $args): Response
	{
		$registryClass = $this->getRegistryClass($request);
		$type = Sanitizer::clean_value($args['type'] ?? '', 'string');

		if (!$type)
		{
			throw new HttpBadRequestException($request, 'Registry type is required');
		}

		// Validate registry type exists
		if (!in_array($type, $registryClass::getAvailableTypes()))
		{
			throw new HttpNotFoundException($request, "Registry type '{$type}' not found");
		}

		$config = $registryClass::getRegistryConfig($type);

		if (!$this->getAcl()->check($config['acl_location'], Acl::READ, $config['acl_app']))
		{
			$response->getBody()->write(json_encode(['error' => 'Permission denied']));
			return $response->withHeader('Content-Type', 'application/json')->withStatus(403);
		}


		// Get query parameters
		$params = $request->getQueryParams();
		$start = (int)($params['start'] ?? 0);
		$limit = (int)($params['limit'] ?? 50);
		$query = Sanitizer::clean_value($params['query'] ?? '', 'string');
		$sort = Sanitizer::clean_value($params['sort'] ?? 'id', 'string');
		$dir = strtoupper(Sanitizer::clean_value($params['dir'] ?? 'ASC', 'string'));
		
		// Validate direction parameter
		if (!in_array($dir, ['ASC', 'DESC'])) {
			$dir = 'ASC';
		}

		// Build search conditions
		$conditions = [];
		if ($query)
		{
			// Multi-field search: OR across all varchar/text fields
			$searchFields = [];
			if (!empty($config['fields']))
			{
				foreach ($config['fields'] as $field)
				{
					if (in_array($field['type'], ['varchar', 'text', 'html']))
					{
						$searchFields[] = $field['name'];
					}
				}
			}
			if (empty($searchFields))
			{
				$searchFields = ['name'];
			}
			$conditions[] = ['_multi_search', 'LIKE', $query, 'fields' => $searchFields];
		}

		// Add filters from query params - only for fields that exist in the registry configuration
		$allowedFilterFields = [];
		if (!empty($config['fields']))
		{
			foreach ($config['fields'] as $field)
			{
				if (isset($field['filter']) && $field['filter'])
				{
					$allowedFilterFields[] = $field['name'];
				}
			}
		}

		foreach ($params as $key => $value)
		{
			if (in_array($key, $allowedFilterFields) && $value !== '')
			{
				// Find field definition to determine proper sanitization type
				$fieldType = 'string'; // Default
				foreach ($config['fields'] as $field) {
					if ($field['name'] === $key) {
						switch ($field['type']) {
							case 'int':
							case 'integer':
								$fieldType = 'int';
								break;
							case 'float':
							case 'double':
							case 'decimal':
							case 'numeric':
								$fieldType = 'float';
								break;
							case 'boolean':
							case 'checkbox':
								$fieldType = 'bool';
								break;
							default:
								$fieldType = 'string';
								break;
						}
						break;
					}
				}
				
				$conditions[$key] = Sanitizer::clean_value($value, $fieldType);
			}
		}

		// Get results using static method with type parameter
		$results = $registryClass::findWhereByType($type, $conditions, [
			'order_by' => $sort,
			'direction' => $dir,
			'limit' => $limit,
			'offset' => $start
		]);

		// Get total count for pagination using efficient COUNT query
		$totalCount = $registryClass::countWhereByType($type, $conditions);

		// Convert model objects to arrays for clean JSON response
		$data = [];
		foreach ($results as $result)
		{
			if (is_object($result) && method_exists($result, 'toArray'))
			{
				$data[] = $result->toArray();
			}
			else
			{
				$data[] = $result;
			}
		}

		// Resolve user-type fields (account_id → display name)
		$registry = $registryClass::forType($type);
		$this->resolveUserFields($data, $registry->getInstanceFieldMap());

		$responseData = [
			'success' => true,
			'data' => $data,
			'total' => $totalCount,
			'start' => $start,
			'limit' => $limit,
			'registry_type' => $type,
			'registry_name' => $config['name'] ?? ucfirst(str_replace('_', ' ', $type))
		];

		$response->getBody()->write(json_encode($responseData));
		return $response->withHeader('Content-Type', 'application/json');
	}

	/**
	 * Get single item by ID
	 * GET /{module}/registry/{type}/{id}
	 * 
	 * @OA\Get(
	 *     path="/{module}/registry/{type}/{id}",
	 *     summary="Get single registry item by ID",
	 *     description="Retrieve a specific registry item by its ID",
	 *     tags={"Generic Registry"},
	 *     @OA\Parameter(
	 *         name="module",
	 *         in="path",
	 *         required=true,
	 *         description="Module name",
	 *         @OA\Schema(type="string", enum={"property", "booking", "rental", "admin"})
	 *     ),
	 *     @OA\Parameter(
	 *         name="type",
	 *         in="path",
	 *         required=true,
	 *         description="Registry type",
	 *         @OA\Schema(type="string")
	 *     ),
	 *     @OA\Parameter(
	 *         name="id",
	 *         in="path",
	 *         required=true,
	 *         description="Registry item ID",
	 *         @OA\Schema(type="integer")
	 *     ),
	 *     @OA\Response(
	 *         response=200,
	 *         description="Success",
	 *         @OA\JsonContent(ref="#/components/schemas/RegistryItemResponse")
	 *     ),
	 *     @OA\Response(
	 *         response=400,
	 *         description="Bad request - invalid parameters",
	 *         @OA\JsonContent(ref="#/components/schemas/ErrorResponse")
	 *     ),
	 *     @OA\Response(
	 *         response=404,
	 *         description="Registry type or item not found",
	 *         @OA\JsonContent(ref="#/components/schemas/ErrorResponse")
	 *     )
	 * )
	 */
	public function show(Request $request, Response $response, array $args): Response
	{
		$registryClass = $this->getRegistryClass($request);
		$type = Sanitizer::clean_value($args['type'] ?? '', 'string');
		$id = isset($args['id']) ? Sanitizer::clean_value($args['id'], 'int') : null;

		if (!$type)
		{
			throw new HttpBadRequestException($request, 'Registry type is required');
		}

		if ($id === null)
		{
			throw new HttpBadRequestException($request, 'ID is required');
		}

		if (!in_array($type, $registryClass::getAvailableTypes()))
		{
			throw new HttpNotFoundException($request, "Registry type '{$type}' not found");
		}

		$config = $registryClass::getRegistryConfig($type);

		if (!$this->getAcl()->check($config['acl_location'], Acl::READ, $config['acl_app']))
		{
			$response->getBody()->write(json_encode(['error' => 'Permission denied']));
			return $response->withHeader('Content-Type', 'application/json')->withStatus(403);
		}

		// Use static method to find item by type and ID
		$item = $registryClass::findByType($type, $id);
		//		_debug_array($item);

		if (!$item)
		{
			throw new HttpNotFoundException($request, "Item not found");
		}

		$responseData = [
			'success' => true,
			'data' => $item->toArray(),
			'registry_type' => $type,
			'registry_name' => $item->getRegistryName()
		];

		$response->getBody()->write(json_encode($responseData));
		return $response->withHeader('Content-Type', 'application/json');
	}

	/**
	 * Create new item
	 * POST /{module}/registry/{type}
	 * 
	 * @OA\Post(
	 *     path="/{module}/registry/{type}",
	 *     summary="Create new registry item",
	 *     description="Create a new registry item of the specified type",
	 *     tags={"Generic Registry"},
	 *     @OA\Parameter(
	 *         name="module",
	 *         in="path",
	 *         required=true,
	 *         description="Module name",
	 *         @OA\Schema(type="string", enum={"property", "booking", "rental", "admin"})
	 *     ),
	 *     @OA\Parameter(
	 *         name="type",
	 *         in="path",
	 *         required=true,
	 *         description="Registry type",
	 *         @OA\Schema(type="string")
	 *     ),
	 *     @OA\RequestBody(
	 *         required=true,
	 *         description="Registry item data - fields vary by registry type. See /registry/{type}/schema for field definitions.",
	 *         @OA\JsonContent(
	 *             type="object",
	 *             description="Dynamic object with fields specific to the registry type",
	 *             @OA\AdditionalProperties(
	 *                 anyOf={
	 *                     @OA\Schema(type="string"),
	 *                     @OA\Schema(type="integer"),
	 *                     @OA\Schema(type="number"),
	 *                     @OA\Schema(type="boolean"),
	 *                     @OA\Schema(type="null")
	 *                 }
	 *             )
	 *         )
	 *     ),
	 *     @OA\Response(
	 *         response=201,
	 *         description="Item created successfully",
	 *         @OA\JsonContent(
	 *             type="object",
	 *             @OA\Property(property="success", type="boolean", example=true),
	 *             @OA\Property(property="data", ref="#/components/schemas/RegistryItem"),
	 *             @OA\Property(property="message", type="string", example="Item created successfully"),
	 *             @OA\Property(property="registry_type", type="string")
	 *         )
	 *     ),
	 *     @OA\Response(
	 *         response=400,
	 *         description="Validation failed or bad request",
	 *         @OA\JsonContent(ref="#/components/schemas/ErrorResponse")
	 *     ),
	 *     @OA\Response(
	 *         response=404,
	 *         description="Registry type not found",
	 *         @OA\JsonContent(ref="#/components/schemas/ErrorResponse")
	 *     ),
	 *     @OA\Response(
	 *         response=500,
	 *         description="Internal server error",
	 *         @OA\JsonContent(ref="#/components/schemas/ErrorResponse")
	 *     )
	 * )
	 */
	public function store(Request $request, Response $response, array $args): Response
	{
		$registryClass = $this->getRegistryClass($request);
		$type = Sanitizer::clean_value($args['type'] ?? '', 'string');

		if (!$type)
		{
			throw new HttpBadRequestException($request, 'Registry type is required');
		}

		if (!in_array($type, $registryClass::getAvailableTypes()))
		{
			throw new HttpNotFoundException($request, "Registry type '{$type}' not found");
		}

		$config = $registryClass::getRegistryConfig($type);

		if (!$this->getAcl()->check($config['acl_location'], Acl::ADD, $config['acl_app']))
		{
			$response->getBody()->write(json_encode(['error' => 'Permission denied']));
			return $response->withHeader('Content-Type', 'application/json')->withStatus(403);
		}

		$data = $request->getParsedBody();

		// Handle JSON request body for POST requests
		if ($data === null || !is_array($data))
		{
			$body = (string) $request->getBody();
			if (!empty($body))
			{
				$data = json_decode($body, true);
				if (json_last_error() !== JSON_ERROR_NONE)
				{
					throw new HttpBadRequestException($request, 'Invalid JSON data');
				}
			}
		}

		if (!is_array($data) || empty($data))
		{
			throw new HttpBadRequestException($request, 'Invalid request data');
		}

		try
		{
			// Sanitize incoming data based on registry field definitions
			$data = $this->sanitizeData($data, $registryClass, $type);

			// Apply default values for 'add' mode
			$data = $this->applyDefaults($data, $config, 'add');

			// Get the registry configuration to check ID field requirements
			$idConfig = $config['id'] ?? ['name' => 'id', 'type' => 'int'];
			$idFieldName = $idConfig['name'] ?? 'id';
			$idFieldType = $idConfig['type'] ?? 'int';

			// Validate ID field requirements based on type
			if ($idFieldType === 'auto')
			{
				// For auto-increment, ID should not be provided by client
				if (isset($data[$idFieldName]) && $data[$idFieldName] !== null && $data[$idFieldName] !== '')
				{
					$response->getBody()->write(json_encode([
						'success' => false,
						'message' => "ID field '{$idFieldName}' should not be provided for auto-increment type",
						'errors' => ["{$idFieldName}" => "ID is auto-generated, do not provide a value"]
					]));
					return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
				}
			}
			elseif (in_array($idFieldType, ['int', 'varchar']))
			{
				// For int/varchar, ID must be provided by client
				if (!isset($data[$idFieldName]) || $data[$idFieldName] === null || $data[$idFieldName] === '')
				{
					$response->getBody()->write(json_encode([
						'success' => false,
						'message' => "ID field '{$idFieldName}' is required for {$idFieldType} type",
						'errors' => ["{$idFieldName}" => "ID value is required"]
					]));
					return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
				}

				// Additional validation for int type
				if ($idFieldType === 'int' && !is_numeric($data[$idFieldName]))
				{
					$response->getBody()->write(json_encode([
						'success' => false,
						'message' => "ID field '{$idFieldName}' must be numeric for int type",
						'errors' => ["{$idFieldName}" => "ID must be a valid integer"]
					]));
					return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
				}
			}

			$item = $registryClass::createForType($type, $data);

			// Validate the data
			$errors = $item->validate();
			if (!empty($errors))
			{
				$response->getBody()->write(json_encode([
					'success' => false,
					'errors' => $errors,
					'message' => 'Validation failed'
				]));
				return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
			}

			// Force creation mode for store operation (even if ID is provided for int/varchar types)
			$success = $item->saveAsNew();

			if (!$success)
			{
				throw new \Exception('Failed to save item');
			}

			$responseData = [
				'success' => true,
				'data' => $item->toArray(),
				'message' => 'Item created successfully',
				'registry_type' => $type
			];

			$response->getBody()->write(json_encode($responseData));
			return $response->withStatus(201)->withHeader('Content-Type', 'application/json');
		}
		catch (\Exception $e)
		{
			$responseData = [
				'success' => false,
				'message' => 'Failed to create item: ' . $e->getMessage()
			];

			$response->getBody()->write(json_encode($responseData));
			return $response->withStatus(500)->withHeader('Content-Type', 'application/json');
		}
	}

	/**
	 * Update existing item
	 * PUT /{module}/registry/{type}/{id}
	 * 
	 * @OA\Put(
	 *     path="/{module}/registry/{type}/{id}",
	 *     summary="Update existing registry item",
	 *     description="Update an existing registry item by its ID",
	 *     tags={"Generic Registry"},
	 *     @OA\Parameter(
	 *         name="module",
	 *         in="path",
	 *         required=true,
	 *         description="Module name",
	 *         @OA\Schema(type="string", enum={"property", "booking", "rental", "admin"})
	 *     ),
	 *     @OA\Parameter(
	 *         name="type",
	 *         in="path",
	 *         required=true,
	 *         description="Registry type",
	 *         @OA\Schema(type="string")
	 *     ),
	 *     @OA\Parameter(
	 *         name="id",
	 *         in="path",
	 *         required=true,
	 *         description="Registry item ID",
	 *         @OA\Schema(type="integer")
	 *     ),
	 *     @OA\RequestBody(
	 *         required=true,
	 *         description="Updated registry item data - fields vary by registry type. See /registry/{type}/schema for field definitions.",
	 *         @OA\JsonContent(
	 *             type="object",
	 *             description="Dynamic object with fields specific to the registry type",
	 *             @OA\AdditionalProperties(
	 *                 anyOf={
	 *                     @OA\Schema(type="string"),
	 *                     @OA\Schema(type="integer"),
	 *                     @OA\Schema(type="number"),
	 *                     @OA\Schema(type="boolean"),
	 *                     @OA\Schema(type="null")
	 *                 }
	 *             )
	 *         )
	 *     ),
	 *     @OA\Response(
	 *         response=200,
	 *         description="Item updated successfully",
	 *         @OA\JsonContent(
	 *             type="object",
	 *             @OA\Property(property="success", type="boolean", example=true),
	 *             @OA\Property(property="data", ref="#/components/schemas/RegistryItem"),
	 *             @OA\Property(property="message", type="string", example="Item updated successfully"),
	 *             @OA\Property(property="registry_type", type="string")
	 *         )
	 *     ),
	 *     @OA\Response(
	 *         response=400,
	 *         description="Validation failed or bad request",
	 *         @OA\JsonContent(ref="#/components/schemas/ErrorResponse")
	 *     ),
	 *     @OA\Response(
	 *         response=404,
	 *         description="Registry type or item not found",
	 *         @OA\JsonContent(ref="#/components/schemas/ErrorResponse")
	 *     ),
	 *     @OA\Response(
	 *         response=500,
	 *         description="Internal server error",
	 *         @OA\JsonContent(ref="#/components/schemas/ErrorResponse")
	 *     )
	 * )
	 */
	public function update(Request $request, Response $response, array $args): Response
	{
		$registryClass = $this->getRegistryClass($request);
		$type = Sanitizer::clean_value($args['type'] ?? '', 'string');
		$id = isset($args['id']) ? Sanitizer::clean_value($args['id'], 'int') : null;

		if (!$type)
		{
			throw new HttpBadRequestException($request, 'Registry type is required');
		}

		if ($id === null)
		{
			throw new HttpBadRequestException($request, 'ID is required');
		}

		if (!in_array($type, $registryClass::getAvailableTypes()))
		{
			throw new HttpNotFoundException($request, "Registry type '{$type}' not found");
		}

		$config = $registryClass::getRegistryConfig($type);

		if (!$this->getAcl()->check($config['acl_location'], Acl::EDIT, $config['acl_app']))
		{
			$response->getBody()->write(json_encode(['error' => 'Permission denied']));
			return $response->withHeader('Content-Type', 'application/json')->withStatus(403);
		}

		// Use static method to find item by type and ID
		$item = $registryClass::findByType($type, $id);

		if (!$item)
		{
			throw new HttpNotFoundException($request, "Item not found");
		}

		$data = $request->getParsedBody();

		// Handle JSON request body for PUT requests
		if ($data === null || !is_array($data))
		{
			$body = (string) $request->getBody();
			if (!empty($body))
			{
				$data = json_decode($body, true);
				if (json_last_error() !== JSON_ERROR_NONE)
				{
					throw new HttpBadRequestException($request, 'Invalid JSON data');
				}
			}
		}

		if (!is_array($data) || empty($data))
		{
			throw new HttpBadRequestException($request, 'Invalid request data');
		}

		try
		{
			// Sanitize incoming data based on registry field definitions
			$data = $this->sanitizeData($data, $registryClass, $type);

			// Apply default values for 'edit' mode
			$data = $this->applyDefaults($data, $config, 'edit');

			// Update the item with new data
			$item->populate($data);

			// Validate the data
			$errors = $item->validate();
			if (!empty($errors))
			{
				$response->getBody()->write(json_encode([
					'success' => false,
					'errors' => $errors,
					'message' => 'Validation failed'
				]));
				return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
			}

			// Save the changes
			$success = $item->save();

			if (!$success)
			{
				throw new \Exception('Failed to update item');
			}

			$responseData = [
				'success' => true,
				'data' => $item->toArray(),
				'message' => 'Item updated successfully',
				'registry_type' => $type
			];

			$response->getBody()->write(json_encode($responseData));
			return $response->withHeader('Content-Type', 'application/json');
		}
		catch (\Exception $e)
		{
			$responseData = [
				'success' => false,
				'message' => 'Failed to update item: ' . $e->getMessage()
			];

			$response->getBody()->write(json_encode($responseData));
			return $response->withStatus(500)->withHeader('Content-Type', 'application/json');
		}
	}

	/**
	 * Delete item
	 * DELETE /{module}/registry/{type}/{id}
	 * 
	 * @OA\Delete(
	 *     path="/{module}/registry/{type}/{id}",
	 *     summary="Delete registry item",
	 *     description="Delete an existing registry item by its ID",
	 *     tags={"Generic Registry"},
	 *     @OA\Parameter(
	 *         name="module",
	 *         in="path",
	 *         required=true,
	 *         description="Module name",
	 *         @OA\Schema(type="string", enum={"property", "booking", "rental", "admin"})
	 *     ),
	 *     @OA\Parameter(
	 *         name="type",
	 *         in="path",
	 *         required=true,
	 *         description="Registry type",
	 *         @OA\Schema(type="string")
	 *     ),
	 *     @OA\Parameter(
	 *         name="id",
	 *         in="path",
	 *         required=true,
	 *         description="Registry item ID to delete",
	 *         @OA\Schema(type="integer")
	 *     ),
	 *     @OA\Response(
	 *         response=200,
	 *         description="Item deleted successfully",
	 *         @OA\JsonContent(
	 *             type="object",
	 *             @OA\Property(property="success", type="boolean", example=true),
	 *             @OA\Property(property="message", type="string", example="Item deleted successfully"),
	 *             @OA\Property(property="registry_type", type="string")
	 *         )
	 *     ),
	 *     @OA\Response(
	 *         response=400,
	 *         description="Bad request - invalid parameters",
	 *         @OA\JsonContent(ref="#/components/schemas/ErrorResponse")
	 *     ),
	 *     @OA\Response(
	 *         response=404,
	 *         description="Registry type or item not found",
	 *         @OA\JsonContent(ref="#/components/schemas/ErrorResponse")
	 *     ),
	 *     @OA\Response(
	 *         response=500,
	 *         description="Internal server error",
	 *         @OA\JsonContent(ref="#/components/schemas/ErrorResponse")
	 *     )
	 * )
	 */
	public function delete(Request $request, Response $response, array $args): Response
	{
		$registryClass = $this->getRegistryClass($request);
		$type = Sanitizer::clean_value($args['type'] ?? '', 'string');
		$id = isset($args['id']) ? Sanitizer::clean_value($args['id'], 'int') : null;

		if (!$type)
		{
			throw new HttpBadRequestException($request, 'Registry type is required');
		}

		if ($id === null)
		{
			throw new HttpBadRequestException($request, 'ID is required');
		}

		if (!in_array($type, $registryClass::getAvailableTypes()))
		{
			throw new HttpNotFoundException($request, "Registry type '{$type}' not found");
		}

		$config = $registryClass::getRegistryConfig($type);

		if (!$this->getAcl()->check($config['acl_location'], Acl::DELETE, $config['acl_app']))
		{
			$response->getBody()->write(json_encode(['error' => 'Permission denied']));
			return $response->withHeader('Content-Type', 'application/json')->withStatus(403);
		}

		// Use static method to find item by type and ID
		$item = $registryClass::findByType($type, $id);

		if (!$item)
		{
			throw new HttpNotFoundException($request, "Item not found");
		}

		try
		{
			$success = $item->delete();

			if (!$success)
			{
				throw new \Exception('Failed to delete item');
			}

			$responseData = [
				'success' => true,
				'message' => 'Item deleted successfully',
				'registry_type' => $type
			];

			$response->getBody()->write(json_encode($responseData));
			return $response->withHeader('Content-Type', 'application/json');
		}
		catch (\Exception $e)
		{
			$responseData = [
				'success' => false,
				'message' => 'Failed to delete item: ' . $e->getMessage()
			];

			$response->getBody()->write(json_encode($responseData));
			return $response->withStatus(500)->withHeader('Content-Type', 'application/json');
		}
	}

	/**
	 * Get available registry types
	 * GET /{module}/registry/types
	 * 
	 * @OA\Get(
	 *     path="/{module}/registry/types",
	 *     summary="Get available registry types for module",
	 *     description="Retrieve all available registry types for the specified module",
	 *     tags={"Generic Registry"},
	 *     @OA\Parameter(
	 *         name="module",
	 *         in="path",
	 *         required=true,
	 *         description="Module name",
	 *         @OA\Schema(type="string", enum={"property", "booking", "rental", "admin"})
	 *     ),
	 *     @OA\Response(
	 *         response=200,
	 *         description="Success",
	 *         @OA\JsonContent(ref="#/components/schemas/RegistryTypesResponse")
	 *     ),
	 *     @OA\Response(
	 *         response=500,
	 *         description="Unable to detect registry class",
	 *         @OA\JsonContent(ref="#/components/schemas/ErrorResponse")
	 *     )
	 * )
	 */
	public function types(Request $request, Response $response): Response
	{
		$registryClass = $this->getRegistryClass($request);
		$acl = $this->getAcl();
		$types = [];

		foreach ($registryClass::getAvailableTypes() as $type)
		{
			$config = $registryClass::getRegistryConfig($type);

			$aclLocation = $config['acl_location'] ?? '.admin';
			$aclApp = $config['acl_app'] ?? 'booking';

			// Skip types the user can't read
			if (!$acl->check($aclLocation, Acl::READ, $aclApp))
			{
				continue;
			}

			// Build permissions
			$permissions = [
				'read' => true, // Already checked above
				'create' => $acl->check($aclLocation, Acl::ADD, $aclApp),
				'write' => $acl->check($aclLocation, Acl::EDIT, $aclApp),
				'delete' => $acl->check($aclLocation, Acl::DELETE, $aclApp),
			];

			// Include the id field definition in the fields array
			$fields = $config['fields'] ?? [];

			// Add the id field definition to the beginning of the fields array
			if (isset($config['id']))
			{
				$idField = $config['id'];
				// Convert to field format if needed
				if (is_array($idField))
				{
					$idFieldDef = [
						'name' => $idField['name'] ?? 'id',
						'type' => $idField['type'] ?? 'int',
						'descr' => $idField['descr'] ?? 'ID',
						'nullable' => $idField['nullable'] ?? false,
						'sortable' => true,
						'filter' => true
					];
					// Add additional properties if they exist
					if (isset($idField['maxlength']))
					{
						$idFieldDef['maxlength'] = $idField['maxlength'];
					}

					// Prepend the id field to the fields array
					array_unshift($fields, $idFieldDef);
				}
			}

			$types[] = [
				'type' => $type,
				'name' => $config['name'] ?? ucfirst(str_replace('_', ' ', $type)),
				'table' => $config['table'] ?? '',
				'acl_location' => $aclLocation,
				'id_field' => $config['id'] ?? ['name' => 'id', 'type' => 'int'],
				'fields' => $fields,
				'permissions' => $permissions
			];
		}

		$responseData = [
			'success' => true,
			'data' => $types
		];

		$response->getBody()->write(json_encode($responseData));
		return $response->withHeader('Content-Type', 'application/json');
	}

	/**
	 * Get schema/field information for a registry type
	 * GET /{module}/registry/{type}/schema
	 * 
	 * @OA\Get(
	 *     path="/{module}/registry/{type}/schema",
	 *     summary="Get registry type schema",
	 *     description="Retrieve field definitions, validation rules, and metadata for a registry type",
	 *     tags={"Generic Registry"},
	 *     @OA\Parameter(
	 *         name="module",
	 *         in="path",
	 *         required=true,
	 *         description="Module name",
	 *         @OA\Schema(type="string", enum={"property", "booking", "rental", "admin"})
	 *     ),
	 *     @OA\Parameter(
	 *         name="type",
	 *         in="path",
	 *         required=true,
	 *         description="Registry type",
	 *         @OA\Schema(type="string")
	 *     ),
	 *     @OA\Response(
	 *         response=200,
	 *         description="Success",
	 *         @OA\JsonContent(
	 *             type="object",
	 *             @OA\Property(property="success", type="boolean", example=true),
	 *             @OA\Property(
	 *                 property="data",
	 *                 type="object",
	 *                 @OA\Property(property="type", type="string", description="Registry type key"),
	 *                 @OA\Property(property="name", type="string", description="Human readable name"),
	 *                 @OA\Property(property="table", type="string", description="Database table"),
	 *                 @OA\Property(property="id_field", type="array", @OA\Items(type="string"), description="ID field configuration"),
	 *                 @OA\Property(property="fields", type="array", @OA\Items(type="object"), description="Field definitions"),
	 *                 @OA\Property(property="field_map", type="object", description="Complete field mapping"),
	 *                 @OA\Property(property="acl_info", type="object", description="Access control information")
	 *             )
	 *         )
	 *     ),
	 *     @OA\Response(
	 *         response=400,
	 *         description="Registry type is required",
	 *         @OA\JsonContent(ref="#/components/schemas/ErrorResponse")
	 *     ),
	 *     @OA\Response(
	 *         response=404,
	 *         description="Registry type not found",
	 *         @OA\JsonContent(ref="#/components/schemas/ErrorResponse")
	 *     )
	 * )
	 */
	public function schema(Request $request, Response $response, array $args): Response
	{
		$registryClass = $this->getRegistryClass($request);
		$type = Sanitizer::clean_value($args['type'] ?? '', 'string');

		if (!$type)
		{
			throw new HttpBadRequestException($request, 'Registry type is required');
		}

		if (!in_array($type, $registryClass::getAvailableTypes()))
		{
			throw new HttpNotFoundException($request, "Registry type '{$type}' not found");
		}

		$config = $registryClass::getRegistryConfig($type);
		// Create instance to get ACL info and field map
		$registry = $registryClass::forType($type);
		$fieldMap = $registry->getInstanceFieldMap();

		// Add lookup_url to select fields and translate labels
		$fields = $config['fields'] ?? [];
		$definedFieldNames = array_map(fn($f) => $f['name'], $fields);

		foreach ($fields as &$field)
		{
			// Translate field descriptions
			if (!empty($field['descr']))
			{
				$field['descr'] = lang($field['descr']);
			}

			if ($field['type'] === 'select' && isset($field['values_def']['method_input']['type']))
			{
				$lookupType = $field['values_def']['method_input']['type'];
				// Detect module from request path for the lookup URL
				$module = $this->detectModuleFromRequest($request) ?? 'booking';
				$field['lookup_url'] = "/{$module}/registry/{$lookupType}/list";
			}
		}
		unset($field);

		// Append custom attributes (where list=1) not already in the fields array
		foreach ($fieldMap as $fieldName => $meta)
		{
			if (
				!empty($meta['custom_field']) &&
				!in_array($fieldName, $definedFieldNames) &&
				!empty($meta['custom_field_meta']['list'])
			)
			{
				$cfMeta = $meta['custom_field_meta'];
				$fields[] = [
					'name' => $fieldName,
					'descr' => $cfMeta['input_text'] ?? $fieldName,
					'type' => $cfMeta['datatype'] ?? 'varchar',
					'custom_field' => true,
				];
			}
		}

		// Build permissions
		$acl = $this->getAcl();
		$aclLocation = $config['acl_location'] ?? '.admin';
		$aclApp = $config['acl_app'] ?? 'booking';
		$permissions = [
			'read' => $acl->check($aclLocation, Acl::READ, $aclApp),
			'create' => $acl->check($aclLocation, Acl::ADD, $aclApp),
			'write' => $acl->check($aclLocation, Acl::EDIT, $aclApp),
			'delete' => $acl->check($aclLocation, Acl::DELETE, $aclApp),
		];

		$responseData = [
			'success' => true,
			'data' => [
				'type' => $type,
				'name' => $config['name'] ?? '',
				'table' => $config['table'] ?? '',
				'id_field' => $config['id'] ?? [],
				'fields' => $fields,
				'field_map' => $fieldMap,
				'acl_info' => $registry->getAclInfo(),
				'permissions' => $permissions
			]
		];

		$response->getBody()->write(json_encode($responseData));
		return $response->withHeader('Content-Type', 'application/json');
	}

	/**
	 * Get list for dropdowns/selects
	 * GET /{module}/registry/{type}/list
	 * 
	 * @OA\Get(
	 *     path="/{module}/registry/{type}/list",
	 *     summary="Get registry items for dropdown/select",
	 *     description="Retrieve a simplified list of registry items suitable for dropdowns and select controls",
	 *     tags={"Generic Registry"},
	 *     @OA\Parameter(
	 *         name="module",
	 *         in="path",
	 *         required=true,
	 *         description="Module name",
	 *         @OA\Schema(type="string", enum={"property", "booking", "rental", "admin"})
	 *     ),
	 *     @OA\Parameter(
	 *         name="type",
	 *         in="path",
	 *         required=true,
	 *         description="Registry type",
	 *         @OA\Schema(type="string")
	 *     ),
	 *     @OA\Parameter(
	 *         name="add_empty",
	 *         in="query",
	 *         description="Add empty '-- Select --' option",
	 *         @OA\Schema(type="boolean", default=false)
	 *     ),
	 *     @OA\Parameter(
	 *         name="selected",
	 *         in="query",
	 *         description="Mark specific item as selected",
	 *         @OA\Schema(type="integer")
	 *     ),
	 *     @OA\Parameter(
	 *         name="{field_name}",
	 *         in="query",
	 *         description="Filter by any field marked as filterable in the registry configuration. Use /registry/{type}/schema to see available filter fields.",
	 *         @OA\Schema(
	 *             anyOf={
	 *                 @OA\Schema(type="string"),
	 *                 @OA\Schema(type="integer"),
	 *                 @OA\Schema(type="number")
	 *             }
	 *         )
	 *     ),
	 *     @OA\Response(
	 *         response=200,
	 *         description="Success",
	 *         @OA\JsonContent(
	 *             type="object",
	 *             @OA\Property(property="success", type="boolean", example=true),
	 *             @OA\Property(
	 *                 property="data",
	 *                 type="array",
	 *                 @OA\Items(
	 *                     type="object",
	 *                     @OA\Property(property="id", type="integer", description="Item ID"),
	 *                     @OA\Property(property="name", type="string", description="Item name"),
	 *                     @OA\Property(property="selected", type="boolean", description="Whether item is selected")
	 *                 )
	 *             ),
	 *             @OA\Property(property="registry_type", type="string")
	 *         )
	 *     ),
	 *     @OA\Response(
	 *         response=400,
	 *         description="Registry type is required",
	 *         @OA\JsonContent(ref="#/components/schemas/ErrorResponse")
	 *     ),
	 *     @OA\Response(
	 *         response=404,
	 *         description="Registry type not found",
	 *         @OA\JsonContent(ref="#/components/schemas/ErrorResponse")
	 *     )
	 * )
	 */
	public function getList(Request $request, Response $response, array $args): Response
	{
		$registryClass = $this->getRegistryClass($request);
		$type = Sanitizer::clean_value($args['type'] ?? '', 'string');

		if (!$type)
		{
			throw new HttpBadRequestException($request, 'Registry type is required');
		}

		if (!in_array($type, $registryClass::getAvailableTypes()))
		{
			throw new HttpNotFoundException($request, "Registry type '{$type}' not found");
		}

		$config = $registryClass::getRegistryConfig($type);
		if (!$this->getAcl()->check($config['acl_location'], Acl::READ, $config['acl_app']))
		{
			$response->getBody()->write(json_encode(['error' => 'Permission denied']));
			return $response->withHeader('Content-Type', 'application/json')->withStatus(403);
		}

		$params = $request->getQueryParams();
		$addEmpty = isset($params['add_empty']) && $params['add_empty'];
		$selected = Sanitizer::clean_value($params['selected'] ?? null, 'string');

		// Apply filters based on registry configuration
		$conditions = [];
		$config = $registryClass::getRegistryConfig($type);
		$allowedFilterFields = ['id']; // Always allow ID filtering
		if (!empty($config['fields']))
		{
			foreach ($config['fields'] as $field)
			{
				if (isset($field['filter']) && $field['filter'])
				{
					$allowedFilterFields[] = $field['name'];
				}
			}
		}

		foreach ($params as $key => $value)
		{
			if (in_array($key, $allowedFilterFields) && $value !== '' && !in_array($key, ['add_empty', 'selected']))
			{
				$conditions[$key] = $value;
			}
		}

		// Determine sort field - prefer 'name' if available, otherwise use first available field
		$sortField = 'id'; // Fallback
		if (!empty($config['fields']))
		{
			foreach ($config['fields'] as $field)
			{
				if ($field['name'] === 'name')
				{
					$sortField = 'name';
					break;
				}
				elseif (isset($field['sortable']) && $field['sortable'] && $sortField === 'id')
				{
					$sortField = $field['name'];
				}
			}
		}

		$items = $registryClass::findWhereByType($type, $conditions, [
			'order_by' => $sortField,
			'direction' => 'ASC'
		]);

		// Format for dropdown
		$list = [];

		if ($addEmpty)
		{
			$list[] = ['id' => '', 'name' => '-- Select --'];
		}

		// Determine display field - prefer 'name' if available, otherwise use first text field
		$displayField = 'id'; // Fallback
		if (!empty($config['fields']))
		{
			foreach ($config['fields'] as $field)
			{
				if ($field['name'] === 'name')
				{
					$displayField = 'name';
					break;
				}
				elseif (in_array($field['type'], ['varchar', 'text']) && $displayField === 'id')
				{
					$displayField = $field['name'];
				}
			}
		}

		foreach ($items as $item)
		{
			$displayValue = property_exists($item, $displayField) && isset($item->$displayField)
				? $item->$displayField
				: "Item #{$item->id}";

			$listItem = [
				'id' => $item->id,
				'name' => $displayValue
			];

			if ($selected && $item->id == $selected)
			{
				$listItem['selected'] = true;
			}

			$list[] = $listItem;
		}

		$responseData = [
			'success' => true,
			'data' => $list,
			'registry_type' => $type
		];

		$response->getBody()->write(json_encode($responseData));
		return $response->withHeader('Content-Type', 'application/json');
	}

	/**
	 * Download all filtered data as CSV
	 * GET /{module}/registry/{type}/download
	 */
	public function download(Request $request, Response $response, array $args): Response
	{
		$registryClass = $this->getRegistryClass($request);
		$type = Sanitizer::clean_value($args['type'] ?? '', 'string');

		if (!$type || !in_array($type, $registryClass::getAvailableTypes()))
		{
			throw new HttpNotFoundException($request, "Registry type '{$type}' not found");
		}

		$config = $registryClass::getRegistryConfig($type);

		if (!$this->getAcl()->check($config['acl_location'], Acl::READ, $config['acl_app']))
		{
			$response->getBody()->write(json_encode(['error' => 'Permission denied']));
			return $response->withHeader('Content-Type', 'application/json')->withStatus(403);
		}

		$params = $request->getQueryParams();
		$query = Sanitizer::clean_value($params['query'] ?? '', 'string');
		$sort = Sanitizer::clean_value($params['sort'] ?? 'id', 'string');
		$dir = strtoupper(Sanitizer::clean_value($params['dir'] ?? 'ASC', 'string'));

		if (!in_array($dir, ['ASC', 'DESC'])) {
			$dir = 'ASC';
		}

		// Build search conditions (same logic as index)
		$conditions = [];
		if ($query)
		{
			$searchFields = [];
			if (!empty($config['fields']))
			{
				foreach ($config['fields'] as $field)
				{
					if (in_array($field['type'], ['varchar', 'text', 'html']))
					{
						$searchFields[] = $field['name'];
					}
				}
			}
			if (empty($searchFields))
			{
				$searchFields = ['name'];
			}
			$conditions[] = ['_multi_search', 'LIKE', $query, 'fields' => $searchFields];
		}

		// Apply filter params
		$allowedFilterFields = [];
		if (!empty($config['fields']))
		{
			foreach ($config['fields'] as $field)
			{
				if (isset($field['filter']) && $field['filter'])
				{
					$allowedFilterFields[] = $field['name'];
				}
			}
		}

		foreach ($params as $key => $value)
		{
			if (in_array($key, $allowedFilterFields) && $value !== '')
			{
				$conditions[$key] = Sanitizer::clean_value($value, 'string');
			}
		}

		// Fetch all rows (no pagination)
		$results = $registryClass::findWhereByType($type, $conditions, [
			'order_by' => $sort,
			'direction' => $dir
		]);

		$data = [];
		foreach ($results as $result)
		{
			$data[] = is_object($result) && method_exists($result, 'toArray') ? $result->toArray() : $result;
		}

		// Resolve user fields
		$registry = $registryClass::forType($type);
		$this->resolveUserFields($data, $registry->getInstanceFieldMap());

		// Build CSV headers from fields. The header is written untranslated, so a field
		// whose descr is a lang key sets export_descr to a readable header instead.
		$fields = $config['fields'] ?? [];
		$csvColumns = [['name' => 'id', 'descr' => 'ID']];
		foreach ($fields as $field)
		{
			$csvColumns[] = ['name' => $field['name'], 'descr' => $field['export_descr'] ?? $field['descr'] ?? $field['name']];
		}

		$registryName = $config['name'] ?? $type;
		$filename = 'registry_' . $type . '_' . date('Y-m-d') . '.csv';

		// Generate CSV
		$output = fopen('php://temp', 'r+');
		// BOM for Excel UTF-8 compatibility
		fwrite($output, "\xEF\xBB\xBF");
		// Header row
		fputcsv($output, array_map(fn($c) => $c['descr'], $csvColumns), ';', '"', '\\');
		// Data rows
		foreach ($data as $row)
		{
			$csvRow = [];
			foreach ($csvColumns as $col)
			{
				$val = $row[$col['name']] ?? '';
				// Strip HTML tags for html-type fields
				if (is_string($val))
				{
					$val = strip_tags($val);
				}
				$csvRow[] = $val;
			}
			fputcsv($output, $csvRow, ';', '"', '\\');
		}

		rewind($output);
		$csv = stream_get_contents($output);
		fclose($output);

		$response->getBody()->write($csv);
		return $response
			->withHeader('Content-Type', 'text/csv; charset=utf-8')
			->withHeader('Content-Disposition', 'attachment; filename="' . $filename . '"');
	}

	/**
	 * Resolve user-type fields (account_id → display name) in a dataset
	 */
	private function resolveUserFields(array &$data, array $fieldMap): void
	{
		// Find fields with datatype 'user'
		$userFields = [];
		foreach ($fieldMap as $fieldName => $meta)
		{
			if (!empty($meta['custom_field_meta']['datatype']) && $meta['custom_field_meta']['datatype'] === 'user')
			{
				$userFields[] = $fieldName;
			}
		}

		if (empty($userFields))
		{
			return;
		}

		// Collect all unique account IDs
		$accountIds = [];
		foreach ($data as $row)
		{
			foreach ($userFields as $field)
			{
				$val = $row[$field] ?? null;
				if ($val && is_numeric($val))
				{
					$accountIds[(int)$val] = true;
				}
			}
		}

		if (empty($accountIds))
		{
			return;
		}

		// Batch-fetch account names
		$accounts = new \App\modules\phpgwapi\controllers\Accounts\Accounts();
		$nameMap = [];
		foreach (array_keys($accountIds) as $accountId)
		{
			try
			{
				$account = $accounts->get($accountId);
				$nameMap[$accountId] = $account ? (string)$account : '';
			}
			catch (\Exception $e)
			{
				$nameMap[$accountId] = '';
			}
		}

		// Replace IDs with names in the dataset
		foreach ($data as &$row)
		{
			foreach ($userFields as $field)
			{
				$val = $row[$field] ?? null;
				if ($val && isset($nameMap[(int)$val]))
				{
					$row[$field] = $nameMap[(int)$val];
				}
			}
		}
	}

	/**
	 * Decode HTML entities in html/text fields.
	 * Legacy data is stored with encoded entities (e.g. &amp;lt;p&amp;gt;)
	 * which need decoding before serving via JSON API.
	 */
	private function decodeHtmlFields(array &$data, array $config): void
	{
		$htmlFields = [];
		foreach (($config['fields'] ?? []) as $field)
		{
			if (in_array($field['type'], ['html', 'text']))
			{
				$htmlFields[] = $field['name'];
			}
		}

		if (empty($htmlFields))
		{
			return;
		}

		foreach ($data as &$row)
		{
			foreach ($htmlFields as $fieldName)
			{
				if (!empty($row[$fieldName]) && is_string($row[$fieldName]))
				{
					$val = $row[$fieldName];
					// Decode HTML entities (handles double-encoded legacy data)
					$val = html_entity_decode($val, ENT_QUOTES | ENT_HTML5, 'UTF-8');
					// Handle remaining numeric character references
					$val = preg_replace_callback('/&#(\d+);/', function ($m) {
						return chr((int)$m[1]);
					}, $val);
					// Second pass for double-encoded values
					if (strpos($val, '&amp;') !== false || strpos($val, '&lt;') !== false)
					{
						$val = html_entity_decode($val, ENT_QUOTES | ENT_HTML5, 'UTF-8');
					}
					$row[$fieldName] = $val;
				}
			}
		}
	}

	/**
	 * Apply default values based on registry configuration
	 */
	private function applyDefaults(array $data, array $config, string $mode): array
	{
		if (empty($config['defaults']))
		{
			return $data;
		}

		$accountId = \App\modules\phpgwapi\services\Settings::getInstance()->get('user')['account_id'] ?? 0;

		foreach ($config['defaults'] as $field => $modes)
		{
			if (!isset($modes[$mode]))
			{
				continue;
			}

			$defaultValue = $modes[$mode];

			switch ($defaultValue)
			{
				case 'current_user':
					$data[$field] = $accountId;
					break;
				case 'now':
					$data[$field] = time();
					break;
				default:
					$data[$field] = $defaultValue;
					break;
			}
		}

		return $data;
	}

	/**
	 * Sanitize incoming data based on registry field definitions
	 * 
	 * @param array $data Raw incoming data
	 * @param string $registryClass Registry class name
	 * @param string $type Registry type
	 * @return array Sanitized data
	 */
	private function sanitizeData(array $data, string $registryClass, string $type): array
	{
		$config = $registryClass::getRegistryConfig($type);
		$sanitizedData = [];
		
		// Get all field definitions including the ID field
		$allFields = $config['fields'] ?? [];
		
		// Add ID field definition if it exists
		if (isset($config['id'])) {
			$idField = $config['id'];
			$idFieldDef = [
				'name' => $idField['name'] ?? 'id',
				'type' => $idField['type'] ?? 'int'
			];
			// Add ID field to the beginning of fields array for processing
			array_unshift($allFields, $idFieldDef);
		}
		
		// Process each field in the data against the field definitions
		foreach ($data as $fieldName => $value) {
			// Find the field definition
			$fieldDef = null;
			foreach ($allFields as $field) {
				if ($field['name'] === $fieldName) {
					$fieldDef = $field;
					break;
				}
			}
			
			// If field is not defined in the registry, skip it (don't include unknown fields)
			if (!$fieldDef) {
				continue;
			}
			
			// Determine the sanitization type based on field definition
			$sanitizeType = 'string'; // Default
			switch ($fieldDef['type']) {
				case 'int':
				case 'integer':
					$sanitizeType = 'int';
					break;
				case 'auto': // Auto-increment IDs are still integers when provided
					$sanitizeType = 'int';
					break;
				case 'float':
				case 'double':
				case 'decimal':
				case 'numeric':
					$sanitizeType = 'float';
					break;
				case 'boolean':
				case 'checkbox':
					$sanitizeType = 'bool';
					break;
				case 'email':
					$sanitizeType = 'email';
					break;
				case 'url':
				case 'link':
					$sanitizeType = 'url';
					break;
				case 'date':
					$sanitizeType = 'date';
					break;
				case 'text':
				case 'textarea':
				case 'html':
					// For text/html fields, allow HTML content
					$sanitizeType = 'html';
					break;
				case 'varchar':
				case 'string':
				case 'select':
				case 'multiple_select':
				case 'location':
				default:
					$sanitizeType = 'string';
					break;
			}
			
			// Sanitize the value
			$sanitizedData[$fieldName] = Sanitizer::clean_value($value, $sanitizeType);
		}
		
		return $sanitizedData;
	}
}
