<?php

use App\modules\phpgwapi\security\Acl;
use App\modules\phpgwapi\services\Settings;
use App\modules\phpgwapi\services\Log;
use App\modules\phpgwapi\services\Cache;
use App\Database\Db;
use App\modules\booking\helpers\CommentParts;
use App\modules\booking\helpers\EventFormFallback;
use App\modules\booking\repositories\HospitalityOrderRepository;
use App\modules\booking\services\HospitalityOrderDiff;

phpgw::import_class('booking.uicommon');

phpgw::import_class('booking.uidocument_building');
phpgw::import_class('booking.uipermission_building');

phpgw::import_class('phpgwapi.uicommon_jquery');

class booking_uievent extends booking_uicommon
{

	public $public_functions = array(
		'index'					 => true,
		'query'					 => true,
		'add'					 => true,
		'edit'					 => true,
		'delete'				 => true,
		'info'					 => true,
		'toggle_show_inactive'	 => true,
		'send_sms_participants'	 => true
	);
	protected
		$account,
		$customer_id,
		$activity_bo,
		$agegroup_bo,
		$audience_bo,
		$organization_bo,
		$resource_bo,
		$sopurchase_order,
		$fields, $display_name;

	public function __construct()
	{
		parent::__construct();
		$this->account = $this->userSettings['account_id'];
		$this->bo = CreateObject('booking.boevent');
		$this->customer_id = CreateObject('booking.customer_identifier');
		$this->activity_bo = CreateObject('booking.boactivity');
		$this->agegroup_bo = CreateObject('booking.boagegroup');
		$this->audience_bo = CreateObject('booking.boaudience');
		$this->organization_bo = CreateObject('booking.boorganization');
		$this->resource_bo = CreateObject('booking.boresource');
		$this->sopurchase_order = createObject('booking.sopurchase_order');
		self::set_active_menu('booking::applications::events');
		$this->fields = array(
			'activity_id', 'name', 'organizer', 'homepage', 'description', 'equipment',
			'resources', 'cost', 'application_id',
			'building_id', 'building_name',
			'contact_name', 'contact_email', 'contact_phone',
			'from_', 'to_', 'active', 'skip_bas', 'audience', 'reminder',
			'is_public', 'sms_total', 'participant_limit', 'customer_internal', 'include_in_list',
			'customer_organization_name', 'customer_organization_id',
			'additional_invoice_information'
		);

		$this->display_name = lang('events');
		Settings::getInstance()->update('flags', ['app_header' => lang('booking') . "::{$this->display_name}"]);
	}

	public function index()
	{
		if (Sanitizer::get_var('phpgw_return_as') == 'json')
		{
			return $this->query();
		}
		$jqcal2 = createObject('phpgwapi.jqcal2');
		$jqcal2->add_listener('filter_from');
		$jqcal2->add_listener('filter_to');

		$data = array(
			'datatable_name' => $this->display_name,
			'form' => array(
				'toolbar' => array(
					'item' => array(
						//							array('type' => 'filter',
						//								'name' => 'completed',
						//								'text' => lang('completed') . ':',
						//								'list' => array(
						//									array('id' => 0, 'name' => lang('Not selected')),
						//									array('id' => -1, 'name' => lang('Not completed')),
						//									array('id' => 1, 'name' => lang('completed'))
						//									),
						//							),
						array(
							'type' => 'filter',
							'name' => 'buildings',
							'text' => lang('Building') . ':',
							'list' => $this->bo->so->get_buildings(),
						),
						array(
							'type' => 'filter',
							'name' => 'activities',
							'text' => lang('Activity') . ':',
							'list' => $this->bo->so->get_activities_main_level(),
						),
						array(
							'type' => 'date-picker',
							'id' => 'from',
							'name' => 'from',
							'value' => '',
							'text' => lang('from') . ':',
						),
						array(
							'type' => 'date-picker',
							'id' => 'to',
							'name' => 'to',
							'value' => '',
							'text' => lang('to') . ':',
						),
						//							array(
						//								'type' => 'link',
						//								'value' => $_SESSION['showall'] ? lang('Show only active') : lang('Show all'),
						//								'href' => self::link(array('menuaction' => $this->url_prefix . '.toggle_show_inactive'))
						//							),
					)
				),
			),
			'datatable' => array(
				'source' => self::link(array('menuaction' => 'booking.uievent.index', 'phpgw_return_as' => 'json')),
				'sorted_by' => array('key' => 0, 'dir' => 'desc'), //id
				'field' => array(
					array(
						'key' => 'id',
						'label' => lang('ID'),
						'formatter' => 'JqueryPortico.formatLink'
					),
					array(
						'key' => 'name',
						'label' => lang('Name'),
					),
					array(
						'key' => 'description',
						'label' => lang('Description'),
					),
					array(
						'key' => 'activity_name',
						'label' => lang('Activity'),
					),
					array(
						'key' => 'customer_organization_name',
						'label' => lang('Organization'),
					),
					array(
						'key' => 'contact_name',
						'label' => lang('Contact'),
					),
					array(
						'key' => 'contact_phone',
						'label' => lang('phone')
					),
					array(
						'key' => 'building_name',
						'label' => lang('Building')
					),
					array(
						'key' => 'resource_names',
						'label' => lang('resources'),
						'sortable' => false,
					),
					array(
						'key' => 'from_',
						'label' => lang('From')
					),
					array(
						'key' => 'to_',
						'label' => lang('To')
					),
					array(
						'key' => 'active',
						'label' => lang('Active')
					),
					array(
						'key' => 'cost',
						'label' => lang('Cost')
					),
					array(
						'key' => 'cost_history',
						'label' => lang('cost history'),
						'sortable' => false,
					),
					array(
						'key' => 'link',
						'hidden' => true
					)
				)
			)
		);
		$data['datatable']['actions'][] = array();
		$data['datatable']['new_item'] = self::link(array('menuaction' => 'booking.uievent.add'));
		self::render_template_xsl('datatable2', $data);
	}

	public function query()
	{
		$filters = array();
		$testdata = Sanitizer::get_var('buildings', 'int', 'REQUEST', null);
		if ($testdata != 0)
		{
			$filters['building_name'] = $this->bo->so->get_building(Sanitizer::get_var('buildings', 'int', 'REQUEST', null));
		}
		else
		{
			unset($filters['building_name']);
		}
		$testdata2 = Sanitizer::get_var('activities', 'int', 'REQUEST', null);
		if ($testdata2 != 0)
		{
			$filters['activity_id'] = $this->bo->so->get_activities(Sanitizer::get_var('activities', 'int', 'REQUEST', null));
		}
		else
		{
			unset($filters['activity_id']);
		}

		$completed = Sanitizer::get_var('completed', 'int', 'REQUEST');

		if ($completed === -1)
		{
			$filters['completed'] = 0;
			$filters['active'] = 1;
		}
		else if ($completed)
		{
			$filters['completed'] = $completed;
		}

		$filter_from = Sanitizer::get_var('from', 'string', 'REQUEST', null);
		$from_date = $filter_from ? $filter_from : Sanitizer::get_var('filter_from', 'string', 'REQUEST', null);

		if ($from_date)
		{
			$filter_from2 = date('Y-m-d', phpgwapi_datetime::date_to_timestamp($from_date));
			$filters['where'][] = "%%table%%" . sprintf(".from_ >= '%s 00:00:00'", Db::getInstance()->db_addslashes($filter_from2));
		}
		$filter_to = Sanitizer::get_var('to', 'string', 'REQUEST', null);
		$to_date = $filter_to ? $filter_to : Sanitizer::get_var('filter_to', 'string', 'REQUEST', null);

		if ($to_date)
		{
			$filter_to2 = date('Y-m-d', phpgwapi_datetime::date_to_timestamp($to_date));
			$filters['where'][] = "%%table%%" . sprintf(".to_ <= '%s 23:59:59'", Db::getInstance()->db_addslashes($filter_to2));
		}

		$search = Sanitizer::get_var('search');
		$order = Sanitizer::get_var('order');
		$columns = Sanitizer::get_var('columns');

		$params = array(
			'start' => Sanitizer::get_var('start', 'int', 'REQUEST', 0),
			'results' => Sanitizer::get_var('length', 'int', 'REQUEST', null),
			'query' => $search['value'],
			'order' => $columns[$order[0]['column']]['data'],
			'sort' => $columns[$order[0]['column']]['data'],
			'dir' => $order[0]['dir'],
			'filters' => $filters
		);


		$events = $this->bo->so->read($params);

		foreach ($events['results'] as &$event)
		{
			$event['from_'] = pretty_timestamp($event['from_']);
			$event['to_'] = pretty_timestamp($event['to_']);
			$event['cost_history'] = count($this->bo->so->get_ordered_costs($event['id']));

			$resources = $this->resource_bo->so->read(array(
				'sort'    => 'sort',
				'results' => 'all',
				'filters' => array('id' => $event['resources']), 'results' => 'all'
			));
			$resource_names = array();
			if ($resources['results'])
			{
				foreach ($resources['results'] as $resource)
				{
					$resource_names[] = $resource['name'];
				}
			}
			$event['resource_names'] = implode(", ", $resource_names);
		}

		array_walk($events["results"], array($this, "_add_links"), "booking.uievent.edit");
		return $this->jquery_results($events);
	}

	private function _combine_dates($from_, $to_)
	{
		return array('from_' => $from_, 'to_' => $to_);
	}

	protected function get_customer_identifier()
	{
		return $this->customer_id;
	}

	protected function extract_customer_identifier(&$data)
	{
		$this->get_customer_identifier()->extract_form_data($data);
	}

	protected function validate_customer_identifier(&$data)
	{
		return $this->get_customer_identifier()->validate($data);
	}

	protected function install_customer_identifier_ui(&$entity)
	{
		$this->get_customer_identifier()->install($this, $entity);
	}

	protected function validate(&$entity)
	{
		$errors = array_merge($this->validate_customer_identifier($entity), $this->bo->validate($entity));
		return $errors;
	}

	protected function extract_form_data($defaults = array())
	{
		$entity = array_merge($defaults, extract_values($_POST, $this->fields));
		$this->agegroup_bo->extract_form_data($entity);
		$this->extract_customer_identifier($entity);
		return $entity;
	}

	protected function extract_and_validate($defaults = array())
	{
		$entity = $this->extract_form_data($defaults);
		$errors = $this->validate($entity);
		return array($entity, $errors);
	}

	/**
	 * The edit form shows the application's participants and audience when the event has none (#1498).
	 * Display only: the caller runs this on a GET, and a POST is validated against the event's own rows.
	 */
	protected function fill_form_from_application(array &$event)
	{
		if (empty($event['application_id']) || (!empty($event['agegroups']) && !empty($event['audience'])))
		{
			return;
		}

		$application = CreateObject('booking.boapplication')->read_single((int)$event['application_id']);
		$event = array_merge($event, EventFormFallback::fillFor($event, $application ?: array()));
	}

	protected function add_comment(&$event, $comment, $type = 'comment')
	{
		$event['comments'][] = array(
			'time' => 'now',
			'author' => $this->current_account_fullname(),
			'comment' => $comment,
			'type' => $type
		);
	}

	protected function add_cost_history(&$event, $comment = '', $cost = '0.00')
	{
		if (!$comment)
		{
			$comment = lang('cost is set');
		}

		$event['costs'][] = array(
			'time' => 'now',
			'author' => $this->current_account_fullname(),
			'comment' => $comment,
			'cost' => (float)$cost
		);
	}

	protected function create_sendt_mail_notification_comment_text($event, $errors)
	{
		$data = array();

		foreach ($errors['allocation'][0] as $e)
		{
			foreach ($event['resources'] as $res)
			{
				$time = $this->bo->so->get_overlap_time_info($res, $e, 'allocation');

				$from_ = new DateTime($time['from']);
				$to_ = new DateTime($time['to']);
				$date = $from_->format('d-m-Y');
				$start = $from_->format('H:i');
				$end = $to_->format('H:i');

				if ($start == $end)
				{
					continue;
				}

				$resource = $this->bo->so->get_resource_info($res);
				$_mymail = $this->bo->so->get_contact_mail($e, 'allocation');

				if (!empty($_mymail[0]['email']))
				{
					$a = $_mymail[0]['email'];
					if (array_key_exists($a, $data))
					{
						$data[$a][] = array(
							'phone' => $_mymail[0]['phone'],
							'date' => $date, 'building' => $event['building_name'],
							'resource' => $resource['name'], 'start' => $start, 'end' => $end
						);
					}
					else
					{
						$data[$a] = array(array(
							'phone' => $_mymail[0]['phone'],
							'date' => $date, 'building' => $event['building_name'],
							'resource' => $resource['name'], 'start' => $start, 'end' => $end
						));
					}
				}

				if (!empty($_mymail[1]['email']))
				{
					$b = $_mymail[1]['email'];
					if (array_key_exists($b, $data))
					{
						$data[$b][] = array(
							'phone' => $_mymail[1]['phone'],
							'date' => $date, 'building' => $event['building_name'],
							'resource' => $resource['name'], 'start' => $start, 'end' => $end
						);
					}
					else
					{
						$data[$b] = array(array(
							'phone' => $_mymail[1]['phone'],
							'date' => $date, 'building' => $event['building_name'],
							'resource' => $resource['name'], 'start' => $start, 'end' => $end
						));
					}
				}
			}
		}

		foreach ($errors['booking'][0] as $e)
		{
			foreach ($event['resources'] as $res)
			{
				$time = $this->bo->so->get_overlap_time_info($res, $e, 'booking');

				$from_ = new DateTime($time['from']);
				$to_ = new DateTime($time['to']);
				$date = $from_->format('d-m-Y');
				$start = $from_->format('H:i');
				$end = $to_->format('H:i');

				if ($start == $end)
				{
					continue;
				}

				$resource = $this->bo->so->get_resource_info($res);
				$_mymail = $this->bo->so->get_contact_mail($e, 'booking');

				if (!empty($_mymail[0]['email']))
				{
					$a = $_mymail[0]['email'];
					if (array_key_exists($a, $data))
					{
						$data[$a][] = array(
							'phone' => $_mymail[0]['phone'],
							'date' => $date, 'building' => $event['building_name'],
							'resource' => $resource['name'], 'start' => $start, 'end' => $end
						);
					}
					else
					{
						$data[$a] = array(array(
							'phone' => $_mymail[0]['phone'],
							'date' => $date, 'building' => $event['building_name'],
							'resource' => $resource['name'], 'start' => $start, 'end' => $end
						));
					}
				}

				if (!empty($_mymail[1]['email']))
				{
					$b = $_mymail[1]['email'];
					if (array_key_exists($b, $data))
					{
						$data[$b][] = array(
							'phone' => $_mymail[1]['phone'],
							'date' => $date, 'building' => $event['building_name'],
							'resource' => $resource['name'], 'start' => $start, 'end' => $end
						);
					}
					else
					{
						$data[$b] = array(array(
							'phone' => $_mymail[1]['phone'],
							'date' => $date, 'building' => $event['building_name'],
							'resource' => $resource['name'], 'start' => $start, 'end' => $end
						));
					}
				}
			}
		}
		return $data;
	}

	public function add()
	{
		$errors = array();
		$isJsonRequest = self::handleJsonPost();
		$default_is_public = !empty($this->userSettings['preferences']['booking']['event_is_public']) && $this->userSettings['preferences']['booking']['event_is_public'] == 'public' ?  1 : 0;
		$event = array(
			'customer_internal' => 0,
			'is_public' => $default_is_public
		);

		if ($_SERVER['REQUEST_METHOD'] == 'POST')
		{
			$event['skip_bas'] = (int)Sanitizer::get_var('skip_bas', 'int');

			array_set_default($_POST, 'from_', array());
			array_set_default($_POST, 'to_', array());

			if (isset($_POST['from_']))
			{
				if (is_array($_POST['from_']))
				{
					foreach ($_POST['from_'] as &$from)
					{
						$from = date("Y-m-d H:i:s", phpgwapi_datetime::date_to_timestamp($from));
					}
					foreach ($_POST['to_'] as &$to)
					{
						$to = date("Y-m-d H:i:s", phpgwapi_datetime::date_to_timestamp($to));
					}
				}
				else
				{
					$_POST['from_'] = date("Y-m-d H:i:s", phpgwapi_datetime::date_to_timestamp($_POST['from_']));
					$_POST['to_'] = date("Y-m-d H:i:s", phpgwapi_datetime::date_to_timestamp($_POST['to_']));
				}
			}

			$event['dates'] = array_map(array($this, '_combine_dates'), (array)$_POST['from_'], (array)$_POST['to_']);

			array_set_default($_POST, 'resources', array());
			$event['active'] = '1';
			$event['completed'] = '0';

			array_set_default($event, 'audience', array());
			array_set_default($event, 'agegroups', array());
			$event['secret'] = $this->generate_secret();
			$event['is_public'] = $default_is_public;
			$event['include_in_list'] = 0;
			$event['building_name'] = $_POST['building_name'];

			if ($_POST['organization_name'] || $_POST['org_id2'])
			{
				if ($_POST['organization_name'])
				{
					$event['customer_organization_name'] = $_POST['organization_name'];
					$event['customer_organization_id'] = $_POST['organization_id'];
					$organization = $this->organization_bo->read_single(intval(Sanitizer::get_var('organization_id', 'POST')));
				}
				else
				{
					$orgid = $this->bo->so->get_org($_POST['org_id2']);
					$event['org_id2'] = $_POST['org_id2'];
					$event['customer_organization_name'] = $orgid['name'];
					$event['customer_organization_id'] = $orgid['id'];
					$organization = $this->organization_bo->read_single(intval($orgid['id']));
				}

				if ($organization['customer_internal'] == 0)
				{
					$_POST['customer_identifier_type'] = $organization['customer_identifier_type'];
					$_POST['customer_internal'] = $organization['customer_internal'];
					if (strlen($organization['customer_organization_number']) == 9)
					{
						$_POST['customer_organization_number'] = $organization['customer_organization_number'];
					}
					else
					{
						$errors['organization_number'] = lang('The organization number is wrong or not present');
					}
				}
				else
				{
					$_POST['customer_identifier_type'] = 'organization_number';
					$_POST['customer_internal'] = $organization['customer_internal'];
					if ((strlen($organization['customer_number']) == 6) || (strlen($organization['customer_number']) == 5))
					{
						$_POST['customer_organization_number'] = $organization['customer_number'];
					}
					else
					{
						$errors['resource_number'] = lang('The resource number is wrong or not present');
					}
				}
				if ($organization['contacts'][0]['name'] != '')
				{
					$_POST['contact_name'] = $organization['contacts'][0]['name'];
					$_POST['contact_email'] = $organization['contacts'][0]['email'];
					$_POST['contact_phone'] = $organization['contacts'][0]['phone'];
				}
				else
				{
					$_POST['contact_name'] = $organization['contacts'][1]['name'];
					$_POST['contact_email'] = $organization['contacts'][1]['email'];
					$_POST['contact_phone'] = $organization['contacts'][1]['phone'];
				}
			}
			if (is_array($event['dates'])) //(!$_POST['application_id'])
			{
				$temp_errors = array();
				foreach ($event['dates'] as $checkdate)
				{
					$event['from_'] = $checkdate['from_'];
					$_POST['from_'] = $checkdate['from_'];
					$event['to_'] = $checkdate['to_'];
					$_POST['to_'] = $checkdate['to_'];
					list($event, $errors) = $this->extract_and_validate($event);
					$time_from = explode(" ", $_POST['from_']);
					$time_to = explode(" ", $_POST['to_']);
					if ($time_from[0] == $time_to[0])
					{
						if ($time_from[1] >= $time_to[1])
						{
							$errors['time'] = lang('Time is set wrong');
						}
					}
					if ($errors != array())
					{
						$temp_errors = $errors;
					}
				}
				$errors = $temp_errors;
			}
			else
			{
				list($event, $errors) = $this->extract_and_validate($event);
				$time_from = explode(" ", $_POST['from_']);
				$time_to = explode(" ", $_POST['to_']);
				if ($time_from[0] == $time_to[0])
				{
					if ($time_from[1] >= $time_to[1])
					{
						$errors['time'] = lang('Time is set wrong');
					}
				}
			}

			if ($_POST['cost'] != 0 and !$event['customer_organization_number'] and !$event['customer_ssn'])
			{
				$errors['invoice_data'] = lang('There is set a cost, but no invoice data is filled inn');
			}
			if ($_POST['cost'] != 0)
			{
				$this->add_cost_history($event, lang('cost is set'), Sanitizer::get_var('cost', 'float'));
			}
			if (($_POST['organization_name'] != '' or $_POST['org_id2'] != '') and isset($errors['contact_name']))
			{
				$errors['contact_name'] = lang('Organization is missing booking charge');
			}
			if (!$errors['event'] && !$errors['from_'] && !$errors['time'] && !$errors['invoice_data'] && !$errors['resource_number'] && !$errors['organization_number'] && !$errors['contact_name'] && !$errors['cost'] && !$errors['activity_id'])
			{
				if (!$_POST['application_id'])
				{
					$allids = array();
					foreach ($event['dates'] as $checkdate)
					{
						$event['from_'] = $checkdate['from_'];
						$event['to_'] = $checkdate['to_'];

						unset($event['comments']);
						if (count($event['dates']) < 2)
						{
							$this->add_comment($event, lang('Event was created'));
							$receipt = $this->bo->add($event);
						}
						else
						{
							$this->add_comment($event, lang('Multiple Events was created'));
							$receipt = $this->bo->add($event);
							$allids[] = array($receipt['id']);
						}
						$this->bo->so->update_id_string($receipt['id']);
					}
					if ($allids)
					{
						$this->bo->so->update_comment($allids);
					}

					/**
					 * Start dealing with the purchase_order..
					 */
					$purchase_order = array('status' => 0, 'customer_id' => -1, 'lines' => array());
					$selected_articles = (array)Sanitizer::get_var('selected_articles');

					foreach ($selected_articles as $selected_article)
					{
						$_article_info = explode('_', $selected_article);

						if (empty($_article_info[0]))
						{
							continue;
						}

						/**
						 * the value selected_articles[]
						 * <mapping_id>_<quantity>_<tax_code>_<ex_tax_price>_<parent_mapping_id>
						 */
						$purchase_order['lines'][] = array(
							'article_mapping_id'	=> $_article_info[0],
							'quantity'				=> $_article_info[1],
							'tax_code'				=> $_article_info[2],
							'ex_tax_price'			=> $_article_info[3],
							'parent_mapping_id'		=> !empty($_article_info[4]) ? $_article_info[4] : null
						);
					}

					if (!empty($purchase_order['lines']))
					{
						$purchase_order['application_id']	 = -1;
						$purchase_order['reservation_type']	 = 'event';
						$purchase_order['reservation_id']	 = $receipt['id'];
						createObject('booking.sopurchase_order')->add_purchase_order($purchase_order);
					}
				}
				else
				{
					$this->add_comment($event, lang('Event was created'));
					$receipt = $this->bo->add($event);
					$this->sopurchase_order->copy_purchase_order_from_application($event, $receipt['id'], 'event');
					$this->bo->so->update_id_string($receipt['id']);
				}
				if ($isJsonRequest) {
					self::sendJsonResponse([
						'id' => $receipt['id'],
						'type' => 'event',
						'edit_url' => '/?menuaction=booking.uievent.edit&id=' . $receipt['id'] . '&secret=' . $event['secret'],
					], 201);
				}
				self::redirect(array(
					'menuaction' => 'booking.uievent.edit', 'id' => $receipt['id'],
					'secret' => $event['secret'], 'warnings' => $errors
				));
			}
			if ($isJsonRequest) {
				// Create failed (e.g. a collision) — return conflict details as JSON so the
				// caller can show the overlap inline instead of navigating away.
				$conflict_details = array();
				$conflict_links = array();
				$collisions = (!empty($event['resources']) && is_array($event['resources']))
					? createObject('booking.soapplication')->get_collision_details($event['resources'], $event['from_'], $event['to_'])
					: array();
				foreach ($collisions as $detail)
				{
					$link = '';
					switch ($detail['type'])
					{
						case 'allocation': $link = self::link(array('menuaction' => 'booking.uiallocation.edit', 'id' => $detail['id'])); break;
						case 'booking':    $link = self::link(array('menuaction' => 'booking.uibooking.edit', 'id' => $detail['id'])); break;
						case 'event':      $link = self::link(array('menuaction' => 'booking.uievent.edit', 'id' => $detail['id'])); break;
					}
					$conflict_details[] = $detail['name'];
					$conflict_links['item_' . count($conflict_links)] = array('name' => $detail['name'], 'link' => $link, 'type' => $detail['type']);
				}
				self::sendJsonResponse(array(
					'errors'           => $errors,
					'conflict_details' => implode(', ', $conflict_details),
					'conflict_links'   => $conflict_links,
					'conflict_count'   => count($conflict_details),
				), 422);
			}
		}
		if ($errors['event'])
		{
			$errors['warning'] = lang('NB! No data will be saved, if you navigate away you will loose all.');
		}
		$default_dates = array_map(array($this, '_combine_dates'), array(''), array(''));
		array_set_default($event, 'dates', $default_dates);

		if (!Sanitizer::get_var('from_report', 'POST'))
		{
			/**
			 * Translate into text
			 */
			if ($errors['allocation'] && is_array($errors['allocation']))
			{
				$errors['allocation'] = lang('Overlaps with existing allocation %1. Remember to send a notification', " #" . implode(', #', $errors['allocation'][0]));
			}
			if ($errors['booking'] && is_array($errors['booking']))
			{
				$errors['booking'] = lang('Overlaps with existing booking %1. Remember to send a notification', " #" . implode(', #', $errors['booking'][0]));
			}
			$this->flash_form_errors($errors);
		}

		self::add_javascript('booking', 'base', 'event.js');
		array_set_default($event, 'resources', array());
		$event['resources_json'] = json_encode(array_map('intval', $event['resources']));
		$event['cancel_link'] = self::link(array('menuaction' => 'booking.uievent.index'));
		array_set_default($event, 'cost', '0');

		$activity_id = Sanitizer::get_var('activity_id', 'int', 'REQUEST', -1);
		$activity_path = $this->activity_bo->get_path($activity_id);
		$top_level_activity = $activity_path ? $activity_path[0]['id'] : -1;
		$activities = $this->activity_bo->fetch_activities();
		$activities = $activities['results'];
		$agegroups = $this->agegroup_bo->fetch_age_groups($top_level_activity);
		$agegroups = $agegroups['results'];
		$audience = $this->audience_bo->fetch_target_audience($top_level_activity);
		$audience = $audience['results'];

		$this->install_customer_identifier_ui($event);

		foreach ($event['dates'] as &$date)
		{
			$date['from_'] = pretty_timestamp($date['from_']);
			$date['to_'] = pretty_timestamp($date['to_']);
		}

		$jqcal2 = createObject('phpgwapi.jqcal2');

		$jqcal2->add_listener('start_date', 'datetime', phpgwapi_datetime::user_localtime(), array('min_date' => phpgwapi_datetime::user_localtime()));
		$jqcal2->add_listener('end_date', 'datetime', phpgwapi_datetime::user_localtime(), array('min_date' => phpgwapi_datetime::user_localtime()));

		$tabs = array();
		$tabs['generic'] = array('label' => lang('Event New'), 'link' => '#event_new');
		$active_tab = 'generic';

		$event['tabs'] = phpgwapi_jquery::tabview_generate($tabs, $active_tab);
		phpgwapi_jquery::formvalidator_generate(array(
			'location',
			'date', 'security', 'file'
		));
		self::adddatetimepicker();
		self::add_javascript('booking', 'base', 'purchase_order_edit.js');

		self::add_javascript('phpgwapi', 'dateformatter', 'dateformatter.js');
		phpgwapi_js::getInstance()->validate_file('alertify', 'alertify.min', 'phpgwapi');
		phpgwapi_css::getInstance()->add_external_file('phpgwapi/js/alertify/css/alertify.min.css');
		phpgwapi_css::getInstance()->add_external_file('phpgwapi/js/alertify/css/themes/bootstrap.min.css');

		$this->add_template_helpers();
		self::render_template_xsl(
			'event_new',
			array(
				'event'		 => $event,
				'activities' => $activities,
				'agegroups'	 => $agegroups,
				'audience'	 => $audience,
				'tax_code_list'	 => json_encode(execMethod('booking.bogeneric.read', array('location_info' => array('type' => 'tax', 'order' => 'id')))),
				'config'	 => CreateObject('phpgwapi.config', 'booking')->read()
			)
		);
	}

	/**
	 *
	 * @param array $receiver
	 * @param string $subject
	 * @param string $body
	 */
	private function send_sms_notification($receiver, $subject, $body)
	{
		if (empty($this->apps['sms']))
		{
			return false;
		}

		$sms_service = CreateObject('sms.sms');
		//html -> text..
		$html2text			 = createObject('phpgwapi.html2text', "{$subject}<br/>{$body}");
		$text				 = $html2text->getText();

		if (is_array($receiver))
		{
			$receivers = $receiver;
		}
		else
		{
			$receivers = array($receiver);
		}

		$final_recipients = array_unique($receivers);

		$account_id = $this->current_account_id();
		$log_success = array();
		$log_error = array();
		foreach ($final_recipients as $final_recipient)
		{
			try
			{
				$sms_res = $sms_service->websend2pv($account_id, $final_recipient, $text);
				if (empty($sms_res[0][0]))
				{
					$log_error[] = $final_recipient;
				}
				else
				{
					$log_success[] = $final_recipient;
				}
			}
			catch (Exception $ex)
			{
				$log_error[] = $final_recipient;
			}
		}
		if ($log_error)
		{
			$log = new Log();
			$log->error(array(
				'text'	 => "SMS to %1 failed <br/>content: %2",
				'p1'	 => implode(', ', $log_error),
				'p2'	 => $text,
				'line'	 => __LINE__,
				'file'	 => __FILE__
			));
		}
	}

	private function send_mailnotification($receiver, $subject, $body)
	{
		$send = CreateObject('phpgwapi.send');

		$config = CreateObject('phpgwapi.config', 'booking');
		$config->read();
		$from = isset($config->config_data['email_sender']) && $config->config_data['email_sender'] ? $config->config_data['email_sender'] : "noreply<noreply@{$this->serverSettings['hostname']}>";

		if (strlen(trim($body)) == 0)
		{
			return false;
		}

		if (strlen($receiver) > 0)
		{
			try
			{
				return $send->msg('email', $receiver, $subject, $body, '', '', '', $from, 'AktivKommune', 'html');
			}
			catch (Exception $e)
			{
				$log = new Log();
				$log->error(array(
					'text'	 => "Email to %1 failed <br/>subject: %2 <br/>content: %3 <br/>error: %4",
					'p1'	 => $receiver,
					'p2'	 => $subject,
					'p3'	 => $body,
					'p4'	 => $e->getMessage(),
					'line'	 => __LINE__,
					'file'	 => __FILE__
				));

				// TODO: Inform user if something goes wrong
			}
		}
	}

	/**
	 * The phone numbers the participant SMS of an event goes to: the participants registered on the event
	 * (reservation_type 'event'), their numbers trimmed, blanks dropped, each number once.
	 *
	 * This is THE rule. send_sms_participants() sends to exactly this list, and edit() asks it whether the
	 * SMS box on the event page is usable at all (see sms_has_no_recipients_for_page), so the page can never
	 * disable the box for an event the button would send for, or the other way round. Do not copy it.
	 *
	 * @param int $event_id
	 * @return array the distinct, trimmed, non-blank phone numbers (empty when nobody can be texted)
	 */
	protected function get_event_sms_recipients( int $event_id )
	{
		$soparticipant = createObject('booking.soparticipant');
		$params = array(
			'results' => -1,
			'filters' => array(
				'reservation_id' => $event_id,
				'reservation_type' => 'event'
			)
		);

		$participants = $soparticipant->read($params);
		$sms_recipients = array();
		foreach ($participants['results'] as $participant)
		{
			$phone = trim((string)$participant['phone']);
			if ($phone !== '')
			{
				$sms_recipients[] = $phone;
			}
		}

		return array_unique($sms_recipients);
	}

	/**
	 * Whether the event page must show the participant SMS as unusable from the start: the SMS is on and
	 * the event has nobody to text (get_event_sms_recipients). This is a convenience for the officer, not
	 * the guard: send_sms_participants() still answers sms_event_no_participants on its own.
	 *
	 * With the SMS off nothing is read and nothing changes on the page (the box is shown as it always was).
	 * If the read fails the page must still render, so the answer is "not unusable": the box stays enabled
	 * and the guard in send_sms_participants() decides when the officer presses send.
	 *
	 * @param int $event_id
	 * @return bool
	 */
	protected function sms_has_no_recipients_for_page( int $event_id )
	{
		if (empty($this->apps['sms']))
		{
			return false;
		}

		try
		{
			return !$this->get_event_sms_recipients($event_id);
		}
		catch (\Throwable $e)
		{
			(new Log())->error(array(
				'text'	 => "Could not tell whether event %1 has participants to text: %2",
				'p1'	 => $event_id,
				'p2'	 => $e->getMessage(),
				'line'	 => __LINE__,
				'file'	 => __FILE__
			));
			return false;
		}
	}

	public function send_sms_participants()
	{
		if (empty($this->apps['sms']))
		{
			Cache::message_set('SMS er deaktivert', 'error');
			return false;
		}

		$id = Sanitizer::get_var('id', 'int');
		$send_sms = Sanitizer::get_var('send_sms', 'bool');
		$sms_content = Sanitizer::get_var('sms_content', 'string');

		$status = 'error';
		$message = 'Nothing...';
		if ($send_sms && $sms_content)
		{
			// Only a positive int names an event. Sanitizer gives null for a missing id, 0 for text, and an array for
			// id[]=...: none of these may reach the helper (its int type would throw, and a (int) cast would turn a
			// non-empty array into event 1 and text that event's participants). They have nobody to text.
			$final_recipients = (is_int($id) && $id > 0) ? $this->get_event_sms_recipients($id) : array();

			// Nobody to send to: say so before anything else is touched. This is checked before the gateway, so an
			// event without participants gets this message even where no gateway is configured.
			if (!$final_recipients)
			{
				return array(
					'status' => 'error',
					'message' => lang('sms_event_no_participants')
				);
			}

			// Checked before CreateObject('sms.sms'): including the sms class dies when no gateway module is available
			// (see sms_is_configured). A named send module whose file is missing throws at include time instead.
			if (!$this->sms_is_configured())
			{
				return array(
					'status' => 'error',
					'message' => lang('sms_not_configured')
				);
			}

			try
			{
				$sms_service = CreateObject('sms.sms');
			}
			catch (\Throwable $e)
			{
				(new Log())->error(array(
					'text'	 => "SMS service could not be created for event %1: %2",
					'p1'	 => $id,
					'p2'	 => $e->getMessage(),
					'line'	 => __LINE__,
					'file'	 => __FILE__
				));
				return array(
					'status' => 'error',
					'message' => lang('sms_not_configured')
				);
			}

			$account_id = $this->current_account_id();
			$log_success = array();
			$log_error = array();
			foreach ($final_recipients as $final_recipient)
			{
				try
				{
					$sms_res = $sms_service->websend2pv($account_id, $final_recipient, $sms_content);
					if (empty($sms_res[0][0]))
					{
						$log_error[] = $final_recipient;
					}
					else
					{
						$log_success[] = $final_recipient;
					}
				}
				catch (\Throwable $ex)
				{
					// A gateway Error (a PHP 8 TypeError) leaves websend2pv's transaction open, and while one is
					// open the next recipient's send is never committed. Close it, so the failed recipient leaves
					// no row and the ones after it are sent as usual (same as uicommon::send_reservation_sms).
					$db = Db::getInstance();
					if ($db->get_transaction())
					{
						$db->transaction_abort();
					}
					$log_error[] = $final_recipient;
				}
			}

			// The numbers come from the public participant form and reach the officer's page through .html() in
			// event.js: they are escaped here, once, on the way into the message.
			$escape = static fn($phone) => htmlspecialchars((string)$phone, ENT_QUOTES, 'UTF-8');
			$parts = array();
			if ($log_success)
			{
				$status = 'ok';
				$parts[] = 'SMS sendt til: ' . implode(',', array_map($escape, $log_success));
			}
			if ($log_error)
			{
				$parts[] = 'SMS feilet for: ' . implode(',', array_map($escape, $log_error));
			}
			$message = implode('<br/>', $parts);

			// Only a send that went out is worth a comment on the event. Adding it is a single INSERT: the old
			// read_single + bo->update of the whole event threw on an event that did not load (no id to
			// authorize the write against) after the SMS had already gone, and the officer saw nothing.
			// The author is the officer's name, as add_comment() always stored: event_edit.xsl prints it verbatim,
			// and add_single_comment() without one writes the account id.
			if ($log_success)
			{
				try
				{
					$this->bo->add_single_comment($id, "SMS: $message", 'comment', $this->current_account_fullname());
				}
				catch (\Throwable $e)
				{
					(new Log())->error(array(
						'text'	 => "SMS sent for event %1, but the comment could not be added: %2",
						'p1'	 => $id,
						'p2'	 => $e->getMessage(),
						'line'	 => __LINE__,
						'file'	 => __FILE__
					));
				}
			}
		}
		return array(
			'status' => $status,
			'message' => $message
		);
	}

	public function edit()
	{
		$id = Sanitizer::get_var('id', 'int');
		if (!$id)
		{
			phpgw::no_access('booking', lang('missing id'));
		}
		$event = $this->bo->read_single($id);
		if (!$event)
		{
			phpgw::no_access('booking', lang('missing entry. Id %1 is invalid', $id));
		}

		if ($_SERVER['REQUEST_METHOD'] !== 'POST')
		{
			$this->fill_form_from_application($event);
		}

		$resource_participant_limit_gross = CreateObject('booking.soresource')->get_participant_limit($event['resources'], true);
		$resource_participant_limit = 0;
		if (!empty($resource_participant_limit_gross['results'][0]['quantity']) && $resource_participant_limit_gross['results'][0]['quantity'] > 0)
		{
			$resource_participant_limit = $resource_participant_limit_gross['results'][0]['quantity'];
			Cache::message_set(lang('overridden participant limit is set to %1', $resource_participant_limit), 'message');
		}

		if ($event['participant_limit'])
		{
			Cache::message_set(lang('overridden participant limit is set to %1', $event['participant_limit']), 'message');
		}
		else if ($resource_participant_limit)
		{
			Cache::message_set(lang('overridden participant limit is set to %1', $resource_participant_limit), 'message');
		}

		$activity_path = $this->activity_bo->get_path($event['activity_id']);
		$top_level_activity = $activity_path ? $activity_path[0]['id'] : 0;

		$building_info = $this->bo->so->get_building_info($id);
		$event['building_id'] = $building_info['id'];
		$event['building_name'] = $building_info['name'];
		$config = CreateObject('phpgwapi.config', 'booking')->read();
		$completed_order_summary = !empty($config['activate_application_articles']) && !empty($event['completed']);
		$stored_cost = $event['cost'];
		$order_resources = $event['resources'];
		$order_application_id = (int)($event['application_id'] ?? 0);
		$completed_reservation = null;
		$can_edit_completed_order = false;
		$completed_order_edit_requested = $_SERVER['REQUEST_METHOD'] === 'POST'
			? (int)Sanitizer::get_var('completed_reservation_id', 'int', 'POST') : 0;
		if ($completed_order_summary)
		{
			$db = Db::getInstance();
			$stmt = $db->prepare("SELECT id, building_id, export_file_id FROM bb_completed_reservation
				WHERE reservation_type = 'event' AND reservation_id = :id");
			$stmt->execute(array(':id' => $id));
			$matches = $stmt->fetchAll(PDO::FETCH_ASSOC);
			if (count($matches) > 1)
			{
				throw new RuntimeException('Multiple completed reservations found for this event.');
			}
			$completed_reservation = $matches[0] ?? null;
			if ($completed_reservation)
			{
				$completed_bo = createObject('booking.bocompleted_reservation');
				$building_role = $completed_bo->accessable_buildings($this->userSettings['id']);
				$can_edit_completed_order = isset($this->userSettings['apps']['admin'])
					|| in_array($completed_reservation['building_id'], $building_role);
			}
		}

		$tabs = array();
		$tabs['generic'] = array('label' => lang('edit event'), 'link' => '#event_edit');
		$active_tab = 'generic';

		$external_site_address = isset($config['external_site_address']) && $config['external_site_address'] ? $config['external_site_address'] : $this->serverSettings['webserver_url'];
		$link = $external_site_address . '/bookingfrontend/?menuaction=bookingfrontend.uibuilding.schedule&id=' . $event['building_id'] . "&date=" . substr($event['from_'], 0, -9);
		$errors = array();
		$customer = array();

		if ($event['customer_identifier_type'])
		{
			$customer['customer_identifier_type'] = $event['customer_identifier_type'];
			$customer['customer_ssn'] = $event['customer_ssn'];
			$customer['customer_organization_number'] = $event['customer_organization_number'];
			$customer['customer_internal'] = $event['customer_internal'];
			$orginfo = $this->bo->so->get_org($event['customer_organization_number']);
			$customer['customer_organization_id'] = $orginfo['id'];
			$customer['customer_organization_name'] = $orginfo['name'];
		}
		else
		{
			$customer['customer_organization_name'] = $event['customer_organization_name'];
			$customer['customer_organization_id'] = $event['customer_organization_id'];
			$organization = $this->organization_bo->read_single($event['customer_organization_id']);
			// Nothing is stored: suggest the organisation's own number, if it has one. Without a number there is
			// nothing to suggest, and «Organisasjonsnummer» with an empty field is not what was stored.
			if (!empty($organization['organization_number']))
			{
				$customer['customer_identifier_type'] = 'organization_number';
				$customer['customer_ssn'] = $organization['customer_internal'];
				$customer['customer_organization_number'] = $organization['organization_number'];
				$customer['customer_internal'] = $organization['customer_internal'];
			}
		}

		if ($_SERVER['REQUEST_METHOD'] == 'POST')
		{
			$event['skip_bas'] = (int)Sanitizer::get_var('skip_bas', 'int');
			$_POST['from_'] = date("Y-m-d H:i:s", phpgwapi_datetime::date_to_timestamp($_POST['from_']));
			$_POST['to_'] = date("Y-m-d H:i:s", phpgwapi_datetime::date_to_timestamp($_POST['to_']));
		}

		if ($_SERVER['REQUEST_METHOD'] == 'POST')
		{
			list($event, $errors) = $this->extract_and_validate($event);
			if ($completed_order_summary && !$completed_order_edit_requested)
			{
				$event['cost'] = $stored_cost;
				$_POST['cost'] = $stored_cost;
			}
			if ($completed_order_edit_requested && (!$completed_order_summary || !$can_edit_completed_order
				|| $completed_order_edit_requested !== (int)($completed_reservation['id'] ?? 0)))
			{
				$errors['global'] = lang('Could not update object due to insufficient permissions');
			}
		}

		$hospitality_cost_ore = 0;
		if ($_SERVER['REQUEST_METHOD'] == 'POST' && !$completed_order_summary && !empty($config['activate_application_articles']) && !empty($event['application_id']))
		{
			$orders = (new HospitalityOrderRepository())->getOrdersWithLinesByApplication((int)$event['application_id']);
			$hospitality_cost_ore = HospitalityOrderDiff::ordersInclOre($orders);
			if ($hospitality_cost_ore === null)
			{
				$errors['cost'] = lang('Unable to calculate hospitality cost');
			}
		}

		if ($event['description'])
		{
			$event['description'] =  html_entity_decode($event['description']);
		}

		if ($event['customer_organization_number'] && empty($event['customer_organization_id']))
		{
			$orginfo = $this->bo->so->get_org($event['customer_organization_number']);
			$event['customer_organization_id'] = $orginfo['id'];
			$event['customer_organization_name'] = $orginfo['name'];
		}

		if ($_SERVER['REQUEST_METHOD'] == 'POST')
		{
			if (!$_POST['customer_organization_name'])
			{
				$event['customer_organization_name'] = Null;
				$event['customer_organization_id'] = Null;
			}
			array_set_default($_POST, 'resources', array());

			/**
			 * Update the bb_event_date - which is used for collision test
			 */
			$event['dates'] = array_map(array($this, '_combine_dates'), array($_POST['from_']), array($_POST['to_']));

			if ($_POST['customer_organization_name'])
			{
				$event['customer_organization_name'] = Sanitizer::get_var('customer_organization_name', 'string', 'POST');
				$event['customer_organization_id'] = Sanitizer::get_var('customer_organization_id', 'int', 'POST');
				$organization = $this->organization_bo->read_single(intval(Sanitizer::get_var('customer_organization_id', 'int')));

				if ((int)$organization['customer_internal'] == 0 || ! Sanitizer::get_var('customer_internal', 'bool', 'POST'))
				{
					$event['customer_identifier_type'] = $event['customer_identifier_type'] ? $event['customer_identifier_type'] : $organization['customer_identifier_type'];

					if (!Sanitizer::get_var('customer_internal', 'bool', 'POST'))
					{
						$event['customer_internal'] = 0;
					}
					else
					{
						$event['customer_internal'] = $organization['customer_internal'];
					}
					
					if (strlen($organization['customer_organization_number']) == 9  && !strlen($event['customer_organization_number'])==9)
					{
						$event['customer_organization_number'] = $organization['customer_organization_number'];
					}
					else if(strlen($event['customer_organization_number'])==9)
					{
						//update the organization number with the existing one in the event
						$organization['customer_organization_number'] = $event['customer_organization_number'];
						$organization['customer_identifier_type'] = 'organization_number';
						$organization['customer_internal'] = 0;
						$this->organization_bo->update($organization);
					}
					else if($event['customer_identifier_type'] == 'ssn' && strlen($event['customer_ssn'])==11)
					{
						if(!$organization['customer_ssn'])
						{
							$organization['customer_ssn'] = $event['customer_ssn'];
							$organization['customer_identifier_type'] = 'ssn';
							$this->organization_bo->update($organization);
						}
					}
					else
					{
						$errors['organization_number'] = lang('The organization number is wrong or not present');
					}
				}
				else
				{
					$event['customer_identifier_type'] = 'organization_number';
					$event['customer_internal'] = $organization['customer_internal'];
					$customer_organization_number = Sanitizer::get_var('customer_organization_number', 'string', 'POST');
					if ((strlen($customer_organization_number) == 6) || (strlen($customer_organization_number) == 5))
					{
						$event['customer_organization_number'] = $customer_organization_number;
					}
					else if ((strlen($organization['customer_number']) == 6) || (strlen($organization['customer_number']) == 5))
					{
						$event['customer_organization_number'] = $organization['customer_number'];
					}
					else
					{
						$errors['resource_number'] = lang('The resource number is wrong or not present');
					}
				}
			}
			// The type extract_customer_identifier() resolved, not the one posted: a type posted with no number
			// is no invoice information, and storing it would put a type on the event with an empty number.
			elseif ($event['customer_identifier_type'] == 'ssn')
			{
				$event['customer_identifier_type'] = 'ssn';
				$event['customer_ssn'] = Sanitizer::get_var('customer_ssn');
			}
			elseif ($event['customer_identifier_type'] == 'organization_number')
			{
				$event['customer_identifier_type'] = 'organization_number';
				$event['customer_organization_number'] = Sanitizer::get_var('customer_organization_number', 'string', 'POST');
				$event['customer_organization_name'] = Sanitizer::get_var('customer_organization_name', 'string', 'POST');
				$event['customer_organization_id'] = Sanitizer::get_var('customer_organization_id', 'int', 'POST');
			}

			/**
			 * Maker sure: Check if organization is registered
			 */

	//		$orginfo = $this->bo->so->get_org($event['customer_organization_id']);
			$orginfo = $this->organization_bo->read_single(intval($event['customer_organization_id']));

			if (empty($orginfo['id']))
			{
				$event['customer_organization_id'] = null;
			}

			if ($_POST['cost'] != 0 and !$event['customer_organization_number'] and !$event['customer_ssn'])
			{
				$errors['invoice_data'] = lang('There is set a cost, but no invoice data is filled inn');
			}

			if (!$errors['event'] and !$errors['resource_number'] and !$errors['organization_number'] and !$errors['invoice_data'] && !$errors['contact_name'] && !$errors['cost'] && empty($errors['global']))
			{
				//			if ( Sanitizer::get_var('sendtorbuilding', 'bool', 'POST') || Sanitizer::get_var('sendtocontact', 'bool', 'POST') || Sanitizer::get_var('sendtocollision', 'bool', 'POST') ||  Sanitizer::get_var('sendsmstocontact', 'bool', 'POST') || Sanitizer::get_var('sendtorbuilding_email1', 'bool', 'POST') || Sanitizer::get_var('sendtorbuilding_email2', 'bool', 'POST'))
				{

					if ((Sanitizer::get_var('sendtocollision', 'bool', 'POST') || Sanitizer::get_var('sendtocontact', 'bool', 'POST') || Sanitizer::get_var('sendtorbuilding', 'bool', 'POST') || Sanitizer::get_var('sendsmstocontact', 'bool', 'POST')  || Sanitizer::get_var('sendtorbuilding_email1', 'bool', 'POST') || Sanitizer::get_var('sendtorbuilding_email2', 'bool', 'POST')) && Sanitizer::get_var('active', 'bool', 'POST'))
					{
						$maildata = $this->create_sendt_mail_notification_comment_text($event, $errors);

						if (Sanitizer::get_var('sendtocollision', 'bool', 'POST'))
						{

							$subject = $config['event_conflict_mail_subject'];
							$body = "<p>" . $config['event_mail_conflict_contact_active_collision'] . "<br />\n" . Sanitizer::get_var('mail', 'html', 'POST') . "\n";
							$body .= '<br /><a href="' . $link . '">Link til ' . $config['application_mail_systemname'] . '</a></p>';
							$body .= "<p>" . $config['application_mail_signature'] . "</p>";
							$sendt = 0;
							$mail_sendt_to = [];
							foreach (array_keys($maildata) as $mail)
							{
								if ($mail == '')
								{
									continue;
								}
								usort($maildata[$mail], function ($a, $b)
								{
									$adate = explode('-', $a['date']);
									$bdate = explode('-', $b['date']);
									$astart = $adate[2] . $adate[1] . $adate[0] . str_replace(':', '', $a['start']);
									$bstart = $bdate[2] . $bdate[1] . $bdate[0] . str_replace(':', '', $b['start']);
									return $astart - $bstart;
								});

								$mailbody = '';
								$comment_text_log = "Reserverasjoner som har blitt overskrevet: \n";
								$mail_sendt_to[] = $mail;
								$sms_resipients = array();
								foreach ($maildata[$mail] as $data)
								{
									$comment_text_log .= $data['date'] . ', ' . $data['building'] . ', ' . $data['resource'] . ', Kl. ' . $data['start'] . ' - ' . $data['end'] . " \n";
									if (!empty($data['phone']))
									{
										$sms_resipients[] = $data['phone'];
									}
								}
								$mailbody .= $body . "<pre>" . $comment_text_log . "</pre>";
								$sendt++;
								$this->send_mailnotification($mail, $subject, $mailbody);
								$this->send_sms_notification(array_unique($sms_resipients), $subject, $mailbody);
							}
							if ($sendt)
							{
								/**start log comment**/
								$comment_text_log = "<span style='color: green;'>" . lang('Message sent about the changes in the reservations') . ':</span><br />';
								$res = array();
								$resname = '';
								foreach ($event['resources'] as $resid)
								{
									$res = $this->bo->so->get_resource_info($resid);
									$resname .= $res['name'] . ', ';
								}
								$comment_text_log .= $event['building_name'] . " (" . substr($resname, 0, -2) . ") " . pretty_timestamp($event['from_']) . " - " . pretty_timestamp($event['to_']);
								$this->add_comment($event, $comment_text_log);
								/**End log comment**/

								/**start log comment**/

								$comment = "<p>Melding om konflikt er sendt til" . implode(', ', $mail_sendt_to) . "<br />\n" . Sanitizer::get_var('mail', 'html', 'POST') . "</p>";
								$this->add_comment($event, $comment);
								/**End log comment**/
							}
						}
						if (Sanitizer::get_var('sendtocontact', 'bool', 'POST'))
						{
							$subject = $config['event_change_mail_subject'];
							$body = "<p>" . $config['event_change_mail'] . "\n<br/>Melding: " . Sanitizer::get_var('mail', 'html', 'POST');
							$body .= '<br /><a href="' . $link . '">Link til ' . $config['application_mail_systemname'] . '</a></p>';
							$this->send_mailnotification($event['contact_email'], $subject, $body);
							$comment = $comment_text_log . '<br />Denne er sendt til ' . $event['contact_email'] . ':<br />';
							$comment .=  Sanitizer::get_var('mail', 'html', 'POST');
							$this->add_comment($event, $comment);
						}
						//sms
						if (Sanitizer::get_var('sendsmstocontact', 'bool', 'POST'))
						{
							$rool = Sanitizer::get_var('mail', 'html', 'POST');
							$phone_number = Sanitizer::get_var('contact_phone', 'string', 'POST');
							$text_message  = array('text' => $rool);
							$newArray = array_map(function ($v)
							{
								return trim(strip_tags($v));
							}, $text_message);

							$phone_number = str_replace(' ', '', $phone_number);

							if (preg_match('/^(\d{2})(\d{2})(\d{2})(\d{2})$/', $phone_number,  $matches))
							{
								$phone_number_validated = 1;
								//implement validation
							}

							if (empty($this->apps['sms']))
							{
								Cache::message_set('SMS er deaktivert', 'error');
							}
							else
							{
								$sms_res = CreateObject('sms.sms')->websend2pv($this->account, $phone_number, $newArray['text']);

								if ($sms_res[0][0])
								{
									$comment = $rool . '<br />Denne er sendt til ' . $phone_number;
									$this->add_comment($event, $comment);
								}
							}
						}

						if (Sanitizer::get_var('sendtorbuilding', 'bool', 'POST') || Sanitizer::get_var('sendtorbuilding_email1', 'bool', 'POST') || Sanitizer::get_var('sendtorbuilding_email2', 'bool', 'POST'))
						{

							$subject = $config['event_mail_building_subject'];

							$body = "<p>" . $config['event_mail_building'] . "<br />\n" . Sanitizer::get_var('mail', 'html', 'POST') . "</p>";

							if ($event['customer_organization_name'])
							{
								$username = $event['customer_organization_name'];
							}
							else
							{
								$username = $event['contact_name'];
							}
							$res = array();
							$resname = '';
							foreach ($event['resources'] as $resid)
							{
								$res = $this->bo->so->get_resource_info($resid);
								$resname .= $res['name'] . ', ';
							}
							$resources = $event['building_name'] . " (" . substr($resname, 0, -2) . ") " . pretty_timestamp($event['from_']) . " - " . pretty_timestamp($event['to_']);

							$body .= '<p>' . $username . ' har fått innvilget et arrangement i ' . $resources . ".";
							$body .= '<br /><a href="' . $link . '">Link til ' . $config['application_mail_systemname'] . '</a></p>';
							$body .= "<p>" . $config['application_mail_signature'] . "</p>";

							$sendt = 0;
							$mail_sendt_to = [];
							/*
								if ($event['contact_email'])
								{
									$sendt++;
									$mail_sendt_to[] = $event['contact_email'];
									$this->send_mailnotification($event['contact_email'], $subject, $body);
								}
*/
							if (Sanitizer::get_var('sendtorbuilding', 'bool', 'POST') && $building_info['email'])
							{
								$sendt++;
								$mail_sendt_to[] = $building_info['email'];
								$this->send_mailnotification($building_info['email'], $subject, $body);
							}
							if (Sanitizer::get_var('sendtorbuilding', 'bool', 'POST') && $building_info['tilsyn_email'])
							{
								$sendt++;
								$mail_sendt_to[] = $building_info['tilsyn_email'];
								$this->send_mailnotification($building_info['tilsyn_email'], $subject, $body);
							}
							if (Sanitizer::get_var('sendtorbuilding', 'bool', 'POST') && $building_info['tilsyn_email2'])
							{
								$sendt++;
								$mail_sendt_to[] = $building_info['tilsyn_email2'];
								$this->send_mailnotification($building_info['tilsyn_email2'], $subject, $body);
							}
							if (Sanitizer::get_var('sendtorbuilding_email1', 'bool', 'POST'))
							{
								$sendt++;
								$mail_sendt_to[] = $_POST['sendtorbuilding_email1'];
								$this->send_mailnotification($_POST['sendtorbuilding_email1'], $subject, $body);
							}
							if (Sanitizer::get_var('sendtorbuilding_email2', 'bool', 'POST'))
							{
								$sendt++;
								$mail_sendt_to[] = $_POST['sendtorbuilding_email2'];
								$this->send_mailnotification($_POST['sendtorbuilding_email2'], $subject, $body);
							}
							if ($sendt <= 0)
							{
								$errors['mailtobuilding'] = lang('Unable to send warning, No mailadresses found');
							}
							else
							{
								$comment_text_log = Sanitizer::get_var('mail', 'string', 'POST');
								$comment = 'Melding om endring er sendt til ansvarlig for bygg: ' . implode(', ', $mail_sendt_to) . '<br />' . $comment_text_log;
								$this->add_comment($event, $comment);
							}
						}
					}
					if (!Sanitizer::get_var('active', 'bool', 'POST') && Sanitizer::get_var('sendtorbuilding', 'bool', 'POST'))
					{

						$subject = $config['event_canceled_mail_subject'];
						$body = $config['event_canceled_mail'] . "<br />\n" . Sanitizer::get_var('mail', 'html', 'POST');

						if ($event['customer_organization_name'])
						{
							$comment_text_log = $event['customer_organization_name'];
						}
						else
						{
							$comment_text_log = $event['contact_name'];
						}
						$res = array();
						$resname = '';
						foreach ($event['resources'] as $resid)
						{
							$res = $this->bo->so->get_resource_info($resid);
							$resname .= $res['name'] . ', ';
						}
						$resources = $event['building_name'] . " (" . substr($resname, 0, -2) . ") " . pretty_timestamp($event['from_']) . " - " . pretty_timestamp($event['to_']);

						//							$comment_text_log = $comment_text_log . ' sitt arrangement i ' . $event['building_name'] . ' ' . date('d-m-Y H:i', strtotime($event['from_'])) . " har blitt kansellert.";
						$comment_text_log = $comment_text_log . ' sitt arrangement har blitt kansellert:';
						$comment_text_log .= "<br />\n" . $resources;

						$body .= "<br />\n" . $comment_text_log;
						$body = html_entity_decode($body);

						$sendt = 0;
						$mail_sendt_to = [];
						if ($building_info['email'])
						{
							$sendt++;
							$mail_sendt_to[] = $building_info['email'];
							$this->send_mailnotification($building_info['email'], $subject, $body);
						}
						if ($building_info['tilsyn_email'])
						{
							$sendt++;
							$mail_sendt_to[] = $building_info['tilsyn_email'];
							$this->send_mailnotification($building_info['tilsyn_email'], $subject, $body);
						}
						if ($building_info['tilsyn_email2'])
						{
							$sendt++;
							$mail_sendt_to[] = $building_info['tilsyn_email2'];
							$this->send_mailnotification($building_info['tilsyn_email2'], $subject, $body);
						}
						if ($_POST['sendtorbuilding_email1'])
						{
							$sendt++;
							$mail_sendt_to[] = $_POST['sendtorbuilding_email1'];
							$this->send_mailnotification($_POST['sendtorbuilding_email1'], $subject, $body);
						}
						if ($_POST['sendtorbuilding_email2'])
						{
							$sendt++;
							$mail_sendt_to[] = $_POST['sendtorbuilding_email2'];
							$this->send_mailnotification($_POST['sendtorbuilding_email2'], $subject, $body);
						}
						if ($sendt <= 0)
						{
							$errors['mailtobuilding'] = lang('Unable to send warning, No mailadresses found');
						}
						else
						{
							$comment = '<span style="color:red;">Dette arrangemenet er kanselert</span>. Denne er sendt til ' . implode(', ', $mail_sendt_to) . '<br />' . Sanitizer::get_var('mail', 'string', 'POST');
							$this->add_comment($event, $comment);
						}
						//						$receipt = $this->bo->update($event);
						//						self::redirect(array('menuaction' => 'booking.uievent.edit', 'id'=>$event['id']));
					}
				}

				/**
				 * Tolerate overlap
				 */
				$_errors = $errors;
				unset($_errors['allocation']);
				unset($_errors['booking']);
				if (!$_errors)
				{
					if (!$completed_order_summary)
					{
						$purchase_order = array(
							'application_id' => !empty($event['application_id']) ? $event['application_id'] : -1,
							'status' => 0,
							'reservation_type' => 'event',
							'reservation_id' => $id,
							'customer_id' => -1,
							'lines' => array()
						);

						$selected_articles = (array)Sanitizer::get_var('selected_articles');

						foreach ($selected_articles as $selected_article)
						{
							$_article_info = explode('_', $selected_article);

							if (empty($_article_info[0]))
							{
								continue;
							}

							/**
							 * the value selected_articles[]
							 * <mapping_id>_<quantity>_<tax_code>_<ex_tax_price>_<parent_mapping_id>
							 */
							$purchase_order['lines'][] = array(
								'article_mapping_id'	=> $_article_info[0],
								'quantity'				=> $_article_info[1],
								'tax_code'				=> $_article_info[2],
								'ex_tax_price'			=> $_article_info[3],
								'parent_mapping_id'		=> !empty($_article_info[4]) ? $_article_info[4] : null
							);
						}

						if (!empty($purchase_order['lines']))
						{
							$purchase_order_id = $this->sopurchase_order->add_purchase_order($purchase_order);
							$purchase_order_result =  $this->sopurchase_order->get_single_purchase_order($purchase_order_id);
							if (isset($purchase_order_result['sum']))
							{
								$event['cost'] = (float)$purchase_order_result['sum'] + $hospitality_cost_ore / 100;
							}
						}
					}

					if ($completed_order_edit_requested)
					{
						try
						{
							$db->transaction_begin();
							$completed_so = $completed_bo->so;
							$locked = $completed_so->lock_for_order_update($completed_order_edit_requested, 'event', $id);
							$total = $completed_so->update_order_lines(
								$order_application_id, 'event', $id, $order_resources,
								(array)Sanitizer::get_var('selected_articles'), Sanitizer::get_var('order_snapshot', 'string', 'POST')
							);
							if ($total !== null)
							{
								$event['cost'] = $total;
							}
							if ($event['cost'] != 0 && !$event['customer_organization_number'] && !$event['customer_ssn'])
							{
								throw new InvalidArgumentException('There is set a cost, but no invoice data is filled inn');
							}
							$stmt = $db->prepare('UPDATE bb_completed_reservation SET cost = :cost WHERE id = :id');
							$stmt->execute(array(':cost' => $event['cost'], ':id' => $completed_order_edit_requested));
							if ($event['cost'] != $stored_cost)
							{
								$this->add_cost_history($event, Sanitizer::get_var('cost_comment'), $event['cost']);
							}
							$receipt = $this->bo->update($event);
							$completed_so->refresh_export_totals($locked['exported']);
							if (!$db->transaction_commit())
							{
								throw new RuntimeException('Transaction failed.');
							}
						}
						catch (InvalidArgumentException $e)
						{
							$db->transaction_abort();
							$errors['global'] = lang($e->getMessage());
						}
						catch (booking_unauthorized_exception $e)
						{
							$db->transaction_abort();
							$errors['global'] = lang('Could not update object due to insufficient permissions');
						}
						catch (Throwable $e)
						{
							$db->transaction_abort();
							throw $e;
						}
					}
					else
					{
						if (!$completed_order_summary && $event['cost'] != $_POST['cost_orig'])
						{
							$this->add_cost_history($event, Sanitizer::get_var('cost_comment'), $event['cost']);
						}
						$receipt = $this->bo->update($event);
					}


					if (!$errors)
					{
						if (empty($event['application_id']))
						{
							self::redirect(array('menuaction' => 'booking.uievent.edit', 'id' => $event['id']));
						}
						else
						{
							self::redirect(array('menuaction' => 'booking.uiapplication.show', 'id' => $event['application_id']));
						}
					}
				}
			}
		}

		/**
		 * Translate into text
		 */
		if ($errors['allocation'])
		{
			$errors['allocation'] = lang('Overlaps with existing allocation %1. Remember to send a notification', " #" . implode(', #', $errors['allocation'][0]));
		}
		if ($errors['booking'])
		{
			$errors['booking'] = lang('Overlaps with existing booking %1. Remember to send a notification', " #" . implode(', #', $errors['booking'][0]));
		}
		$this->flash_form_errors($errors);
		if (!empty($customer['customer_identifier_type']))
		{
			$event['customer_identifier_type'] = $customer['customer_identifier_type'];
			$event['customer_ssn'] = $customer['customer_ssn'];
			$event['customer_organization_number'] = $customer['customer_organization_number'];
			$event['customer_internal'] = $customer['customer_internal'];
		}

		$event['from_'] = pretty_timestamp($event['from_']);
		$event['to_'] = pretty_timestamp($event['to_']);

		$jqcal2 = createObject('phpgwapi.jqcal2');
		$jqcal2->add_listener('from_', 'datetime', phpgwapi_datetime::date_to_timestamp($event['from_']));
		$jqcal2->add_listener('to_', 'datetime', phpgwapi_datetime::date_to_timestamp($event['to_']));
		phpgwapi_jquery::load_widget('datepicker');

		self::add_javascript('booking', 'base', 'event.js');
		self::add_template_file('purchase_order_summary');

		$completed_reservations = $completed_order_summary ? array() : CreateObject('booking.socompleted_reservation')->read(array(
			'filters'	 => array(
				'reservation_type'	 => 'event',
				'reservation_id'	 => $event['id'],
				'exported'			 => null
			),
			'results'	 => -1
		));

		if (!empty($config['activate_application_articles']))
		{
			if ($completed_order_summary)
			{
				$event['completed_order_summary'] = 1;
				if ($can_edit_completed_order && empty($completed_reservation['export_file_id']))
				{
					$event['completed_order_editable'] = 1;
					$event['completed_reservation_id'] = (int)$completed_reservation['id'];
					self::add_javascript('phpgwapi', 'dateformatter', 'dateformatter.js');
					self::add_javascript('booking', 'base', 'purchase_order_edit.js');
				}
				else
				{
					$article_bo = createObject('booking.boarticle_mapping');
					$purchase_order = $this->sopurchase_order->get_purchase_order($event['application_id'], 'event', $event['id']);
					$event['articles'] = $article_bo->completed_reservation_articles(
						$article_bo->get_articles($event['resources']), $purchase_order['lines'] ?? array()
					);
					$event['article_total'] = number_format(array_sum(array_column($event['articles'], 'selected_sum')), 2, '.', '');
				}
			}
			elseif (!empty($completed_reservations['results'][0]['exported']))
			{
				self::add_javascript('bookingfrontend', 'base', 'purchase_order_show.js');
			}
			else
			{
				self::add_javascript('booking', 'base', 'purchase_order_edit.js');
			}
		}

		if (!$completed_order_summary)
		{
			self::add_javascript('booking', 'base', 'hospitality_order_show.js');
		}

		$event['resources_json'] = json_encode(array_map('intval', $event['resources']));
		$event['application_link'] = self::link(array(
			'menuaction' => 'booking.uiapplication.show',
			'id' => $event['application_id']
		));
		$event['cancel_link'] = self::link(array('menuaction' => 'booking.uiapplication.index'));
		$event['editable'] = true;
		$activities = $this->activity_bo->fetch_activities();
		$activities = $activities['results'];
		#			$comments = array_reverse($event['comments']);
		$comments = $this->bo->so->get_ordered_comments($id);

		/**
		 * Start hack
		 */
		$external_site_address = !empty($config['external_site_address']) ? $config['external_site_address'] : $this->serverSettings['webserver_url'];
		$internal_site_address = $this->serverSettings['webserver_url'];

		foreach ($comments as  &$comment)
		{
			$comment['comment'] = str_replace($external_site_address, $internal_site_address, $comment['comment']);
			// The history prints the parts, never the stored string: it is HTML that people outside the
			// building can write into, and event_edit.xsl has no way to print it that is safe.
			$comment['parts'] = CommentParts::parse($comment['comment']);
			unset($comment['comment']);
		}
		/**
		 * End hack
		 */

		$cost_history = $this->bo->so->get_ordered_costs($id);
		$agegroups = $this->agegroup_bo->fetch_age_groups($top_level_activity, $include_inactive = true);
		$agegroups = $agegroups['results'];
		$audience = $this->audience_bo->fetch_target_audience($top_level_activity);
		$audience = $audience['results'];
		$event['audience_json'] = json_encode(array_map('intval', (array)$event['audience']));

		$this->install_customer_identifier_ui($event);
		$this->add_template_helpers();

		phpgwapi_jquery::formvalidator_generate(array(
			'location', 'date', 'security',
			'file'
		));

		phpgwapi_js::getInstance()->validate_file('alertify', 'alertify.min', 'phpgwapi');
		phpgwapi_css::getInstance()->add_external_file('phpgwapi/js/alertify/css/alertify.min.css');
		phpgwapi_css::getInstance()->add_external_file('phpgwapi/js/alertify/css/themes/bootstrap.min.css');

		$event['tabs'] = phpgwapi_jquery::tabview_generate($tabs, $active_tab);
		//              echo '<pre>'; print_r($event);echo '</pre>';
		// The participant SMS box starts disabled, with the message the button would answer, for an event that
		// has nobody to text. A participant who registers after this page was rendered is not seen until a reload.
		$sms_no_recipients = $this->sms_has_no_recipients_for_page((int)$id);
		self::render_template_xsl('event_edit', array(
			'sms_no_recipients' => $sms_no_recipients ? 1 : 0,
			'event'			 => $event,
			'activities'	 => $activities,
			'agegroups'		 => $agegroups,
			'audience'		 => $audience,
			'comments'		 => $comments,
			'cost_history'	 => $cost_history,
			'config'		 => $config,
			'tax_code_list'	 => json_encode(execMethod('booking.bogeneric.read', array('location_info' => array('type' => 'tax', 'order' => 'id')))),
		));
	}

	public function delete()
	{
		$event_id = Sanitizer::get_var('id', 'int');
		$application_id = Sanitizer::get_var('application_id', 'int');

		if ($this->acl->check('admin', Acl::ADD, 'booking'))
		{
			$this->bo->so->delete_event($event_id);
		}
		else
		{
			Cache::message_set('Mangler rettighet for å slette', 'error');
		}
		if (isset($application_id))
		{
			self::redirect(array('menuaction' => 'booking.uiapplication.show', 'id' => $application_id));
		}
		else
		{
			self::redirect(array('menuaction' => 'booking.uievent.index'));
		}
	}

	public function info()
	{
		$event = $this->bo->read_single(Sanitizer::get_var('id', 'int'));

		if ($this->flags['currentapp'] == 'booking')
		{
			$event['is_public'] = 1;
		}

		$resources = $this->resource_bo->so->read(array(
			'filters' => array('id' => $event['resources']),
			'sort' => 'name'
		));
		$event['resources'] = $resources['results'];
		$res_names = array();
		foreach ($event['resources'] as $res)
		{
			$res_names[] = $res['name'];
		}
		$event['resource'] = Sanitizer::get_var('resource');
		$event['resource_info'] = join(', ', $res_names);
		$event['application_link'] = self::link(array(
			'menuaction' => 'booking.uiapplication.show',
			'id' => $event['application_id']
		));
		$event['building_link'] = self::link(array(
			'menuaction' => 'booking.uibuilding.show',
			'id' => $event['resources'][0]['buildings'][0]
		));
		$event['org_link'] = self::link(array(
			'menuaction' => 'booking.uiorganization.show',
			'id' => $event['organization_id']
		));
		$event['add_link'] = self::link(array(
			'menuaction' => 'booking.uibooking.add',
			'allocation_id' => $event['id'], 'from_' => $event['from_'], 'to_' => $event['to_'],
			'resource' => $event['resource']
		));
		$event['when'] = pretty_timestamp($event['from_']) . ' - ' . pretty_timestamp($event['to_']);

		$event['edit_link'] = self::link(array(
			'menuaction' => 'booking.uievent.edit',
			'id' => $event['id']
		));

		self::render_template_xsl('event_info', array('event' => $event));
		phpgwapi_xslttemplates::getInstance()->set_output('wml'); // Evil hack to disable page chrome
	}
}
