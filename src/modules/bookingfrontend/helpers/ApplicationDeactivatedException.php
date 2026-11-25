<?php

namespace App\modules\bookingfrontend\helpers;

/**
 * An application, or a booking, cannot be made for a resource: «Deaktiver søknad (frontend)» is set on the
 * resource or on a building that holds it (ref #1567). Controllers answer it with 422 and the code, so the client
 * can tell it from the other refusals without reading the message; the message is shown through the
 * translation key (module bookingfrontend), the way the websocket server's refusals are.
 */
class ApplicationDeactivatedException extends \InvalidArgumentException
{
	public const CODE = 'application_deactivated';

	/** @var int[] */
	private array $resourceIds;
	/** @var string[] */
	private array $resourceNames;

	/**
	 * @param int[] $resourceIds The refused resources
	 * @param string[] $resourceNames Their names, in the same order
	 */
	public function __construct(array $resourceIds, array $resourceNames = [])
	{
		$this->resourceIds = array_values($resourceIds);
		$this->resourceNames = array_values($resourceNames);

		parent::__construct('Applications are deactivated for resource ' . implode(', ', $this->resourceIds));
	}

	/** @return int[] */
	public function getResourceIds(): array
	{
		return $this->resourceIds;
	}

	/** @return string[] */
	public function getResourceNames(): array
	{
		return $this->resourceNames;
	}

	/**
	 * The 422 body: the shape the price-choice refusal uses, plus the key the client translates and the refused
	 * resources.
	 */
	public function toResponseBody(): array
	{
		return [
			'error' => $this->getMessage(),
			'errors' => [$this->getMessage()],
			'code' => self::CODE,
			'translationKey' => self::CODE,
			'resource_ids' => $this->resourceIds,
			'resource_names' => $this->resourceNames,
		];
	}
}
