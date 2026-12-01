<?php

use App\Database\Db;
use App\modules\phpgwapi\services\Settings;

phpgw::import_class('booking.uicommon');
phpgw::import_class('booking.sopermission');

phpgw::import_class('booking.uidocument_building');
phpgw::import_class('booking.uipermission_building');
phpgw::import_class('phpgwapi.datetime');

//	phpgw::import_class('phpgwapi.uicommon_jquery');

class booking_uicompleted_reservation extends booking_uicommon
{

	const SESSION_EXPORT_FILTER_KEY = 'export_filters';

	public $public_functions = array(
		'index' => true,
		'query' => true,
		'show' => true,
		'edit' => true,
		'export' => true,
		'toggle_show_all_completed_reservations' => true,
	);
	protected
		$module = 'booking',
		$fields = array(
			'cost',
			'organization_id',
			'customer_organization_number',
			'customer_ssn',
			'customer_type',
			'description',
			'article_description'
		),
		$customer_id,
		$export_filters = array();

	var $db, $display_name;
	public function __construct()
	{
		parent::__construct();
		$this->bo = CreateObject('booking.bocompleted_reservation');
		$this->customer_id = CreateObject('booking.customer_identifier');
		self::set_active_menu('booking::invoice_center::completed_reservations');
		$this->url_prefix = 'booking.uicompleted_reservation';
		$this->restore_export_filters();

		$this->display_name = lang('completed reservations');
		Settings::getInstance()->update('flags', ['app_header' => lang('booking') . "::{$this->display_name}"]);
	}

	public function link_to($action, $params = array())
	{
		return $this->link($this->link_to_params($action, $params));
	}

	public function redirect_to($action, $params = array())
	{
		return self::redirect($this->link_to_params($action, $params));
	}

	public function link_to_params($action, $params = array())
	{
		if (isset($params['ui']))
		{
			$ui = $params['ui'];
			unset($params['ui']);
		}
		else
		{
			$ui = 'completed_reservation';
		}

		$action = sprintf($this->module . '.ui%s.%s', $ui, $action);
		return array_merge(array('menuaction' => $action), $params);
	}

	protected function restore_export_filters()
	{
		if ($export_key = Sanitizer::get_var('export_key', 'string', 'REQUEST', null))
		{
			if (is_array($export_filters = $this->ui_session_get(self::SESSION_EXPORT_FILTER_KEY . '_' . $export_key)))
			{
				$this->export_filters = $export_filters;
			}
		}
	}

	protected function store_export_filters($filters)
	{
		$export_key = md5(print_r($filters, true));
		$this->ui_session_set(self::SESSION_EXPORT_FILTER_KEY . '_' . $export_key, $filters);
		return $export_key;
	}

	public function export()
	{
		//TODO: also filter on exported value
		$filter_values = extract_values($_GET, array(
			'season_id',
			'season_name',
			'building_id',
			'building_name',
			'to'
		), array('prefix' => 'filter_', 'preserve_prefix' => true));
		$export_key = $this->store_export_filters($filter_values);

		$forward_values = extract_values($_GET, array(
			'season_id',
			'season_name',
			'building_id',
			'building_name',
			'to'
		), array('prefix' => 'filter_'));
		isset($forward_values['to']) and $forward_values['to_'] = $forward_values['to'];
		$forward_values['export_key'] = $export_key;
		$forward_values['ui'] = 'completed_reservation_export';
		$this->redirect_to('add', $forward_values);
		return;
	}

	public function toggle_show_all_completed_reservations()
	{
		if (isset($_SESSION['show_all_completed_reservations']) && !empty($_SESSION['show_all_completed_reservations']))
		{
			$this->bo->unset_show_all_completed_reservations();
		}
		else
		{
			$this->bo->show_all_completed_reservations();
		}
		self::redirect(array('menuaction' => $this->url_prefix . '.index'));
	}

	public function index()
	{
		if (Sanitizer::get_var('phpgw_return_as') == 'json')
		{
			return $this->query();
		}

		if (Sanitizer::get_var('export'))
		{
			return $this->export();
		}

		$jqcal2 = createObject('phpgwapi.jqcal2');
		$jqcal2->add_listener('filter_from', 'date', $_GET['filter_from'] ?? 0);
		$jqcal2->add_listener('filter_to', 'date', $_GET['filter_to'] ?? 0);
		phpgwapi_jquery::load_widget('datepicker');

		self::add_javascript('booking', 'base', 'completed_reservation.js');

		$data = array(
			'datatable_name' => $this->display_name,
			'form' => array(
				'toolbar' => array(
					'item' => array(
						array(
							'type' => 'autocomplete',
							'name' => 'building',
							'ui' => 'building',
							'text' => lang('Building') . ':',
							'onItemSelect' => 'updateBuildingFilter',
							'onClearSelection' => 'clearBuildingFilter'
						),
						array(
							'type' => 'autocomplete',
							'name' => 'season',
							'ui' => 'season',
							'text' => lang('Season') . ':',
							'depends' => 'building',
							'requestGenerator' => 'requestWithBuildingFilter',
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
							'text' => lang('To') . ':',
						),
					)
				),
			),
			'datatable' => array(
				'source' => $this->link_to('index', array('phpgw_return_as' => 'json')),
				'sorted_by' => array('key' => 0, 'dir' => 'desc'), //id
				'select_all'	=> true,
				'allrows'		 => true,
				'field' => array(
					array(
						'key' => 'id',
						'label' => lang('ID'),
						'formatter' => 'JqueryPortico.formatLink'
					),
					array(
						'key' => 'reservation_type',
						'label' => lang('Res. Type'),
						'formatter' => 'JqueryPortico.formatLinkGeneric',
					),
					array(
						'key' => 'reservation_id',
						'label' => lang('reservation'),
						'sortable' => false
					),
					array(
						'key' => 'article_description',
						'label' => lang('Description'),
					),
					array(
						'key' => 'building_name',
						'label' => lang('Building'),
					),
					array(
						'key' => 'organization_name',
						'label' => lang('Organization'),
					),
					array(
						'key' => 'contact_name',
						'label' => lang('Contact'),
						'sortable' => false
					),
					array(
						'key' => 'customer_type',
						'label' => lang('Cust. Type'),
					),
					array(
						'key' => 'customer_identifier',
						'label' => lang('Customer ID'),
						'sortable' => false,
					),
					array(
						'key' => 'from_',
						'label' => lang('From'),
					),
					array(
						'key' => 'to_',
						'label' => lang('To'),
					),
					array(
						'key' => 'cost',
						'label' => lang('Cost'),
					),
					array(
						'key' => 'exported',
						'label' => lang('Exported'),
						'formatter' => 'JqueryPortico.formatLinkGeneric',
					),
					array(
						'key' => 'export_file_id',
						'label' => lang('Export File'),
						'formatter' => 'JqueryPortico.formatLinkGeneric',
					),
					array(
						'key' => 'invoice_file_order_id',
						'label' => lang('Order id'),
					),
					array(
						'key' => 'select',
						'label' => lang('select'),
						'formatter' => 'myFormatterCheck',
						'sortable' => false,
					),
					array(
						'key' => 'link',
						'hidden' => true
					)
				)
			)
		);

		$FormatterCheck = <<<JS
				var myFormatterCheck = function (key, oData)
				{
					if (isNaN(parseInt(oData['exported'].label)))
					{
						return  "<center><input type=\"checkbox\" class=\"mychecks\"  name=\"process[]\" value=\"" + oData['id'] + "\"/></center>";
					}
				};
JS;

		phpgwapi_js::getInstance()->add_code('', $FormatterCheck, true);

		$data['filters'] = $this->export_filters;

		$data['datatable']['actions'][] = array(
			'my_name'		 => 'Export',
			'type'			 => 'custom',
			'className'		 => 'save',
			'custom_code'	 => "export_completed_reservations();",
			'text'			 => lang('Export') . '...',
		);

		$data['datatable']['actions'][] = array(
			'my_name'	 => 'toggle_inactive',
			'className'	 => 'save',
			'type'		 => 'custom',
			'statustext' => $_SESSION['show_all_completed_reservations'] ? lang('Show only unexported') : lang('Show all'),
			'text'		 => $_SESSION['show_all_completed_reservations'] ? lang('Show only unexported') : lang('Show all'),
			'custom_code'	 => 'window.open("' . $this->link_to('toggle_show_all_completed_reservations') . '", "_self");',
		);

		$data['datatable']['actions'][] = array(
			'my_name'		 => 'Archive',
			'type'			 => 'custom',
			'className'		 => 'save',
			'custom_code'	 => "archive_completed_reservations();",
			'text'			 => 'Arkiver' . '...',
		);

		self::render_template_xsl('datatable2', $data);
	}

	protected function add_current_customer_identifier_info(&$data)
	{
		$this->get_customer_identifier()->add_current_identifier_info($data);
	}

	public function query()
	{
		$search = Sanitizer::get_var('search');
		$order = Sanitizer::get_var('order');
		$columns = Sanitizer::get_var('columns');

		$start = Sanitizer::get_var('start', 'int', 'REQUEST', 0);
		$results = Sanitizer::get_var('length', 'int', 'REQUEST', null);
		$query = $search['value'];
		$sort = $columns[$order[0]['column']]['data'];
		$dir = $order[0]['dir'];
		/*
			 * Due to problem on order with offset - we need to set an additional parameter in some cases
			 * http://stackoverflow.com/questions/13580826/postgresql-repeating-rows-from-limit-offset
			 */

		switch ($sort)
		{
			case 'cost':
				$_sort = array('cost', 'id');
				break;
			case 'reservation_type':
				$_sort = array('reservation_type', 'id');
				break;
			case 'building_name':
				$_sort = array('building_name', 'id');
				break;
			case 'organization_name':
				$_sort = array('organization_name', 'id');
				break;
			case 'contact_name':
				$_sort = array('contact_name', 'id');
				break;
			case 'customer_type':
				$_sort = array('customer_type', 'id');
				break;
			case 'from_':
				$_sort = array('from_', 'id');
				break;
			case 'to_':
				$_sort = array('to_', 'id');
				break;
			case 'exported':
				$_sort = array('exported', 'id');
				break;
			case 'export_file_id':
				$_sort = array('export_file_id', 'id');
				break;
			default:
				$_sort = $sort;
				break;
		}

		$filters = array();
		foreach ($this->bo->so->get_field_defs() as $field => $params)
		{
			if (Sanitizer::get_var("filter_{$field}"))
			{
				$filters[$field] = Sanitizer::get_var("filter_{$field}");
			}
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

		if (
			!isset($this->userSettings['apps']['admin']) && // admin users should have access to all buildings
			!$this->bo->has_role(booking_sopermission::ROLE_MANAGER)
		)
		{ // users with the booking role admin should have access to all buildings
			$accessable_buildings = $this->bo->accessable_buildings($this->userSettings['id']);

			// if no buildings are searched for, show all accessable buildings
			if (!isset($filters['building_id']))
			{
				$filters['building_id'] = $accessable_buildings;
			}
			else
			{ // before displaying search result, check if the building search for is accessable
				if (!in_array($filters['building_id'], $accessable_buildings))
				{
					$filters['building_id'] = -1;
					unset($filters['building_name']);
				}
			}
		}

		if (!isset($_SESSION['showall']))
		{
			$filters['active'] = "1";
		}

		if (!isset($_SESSION['show_all_completed_reservations']))
		{
			$filters['exported'] = null;
		}

		$params = array(
			'start' => $start,
			'results' => $results,
			'query' => $query,
			'sort' => $_sort,
			'dir' => $dir,
			'filters' => $filters
		);

		$reservations = $this->bo->so->read($params);

		array_walk($reservations["results"], array($this, "_add_links"), $this->module . ".uicompleted_reservation.show");
		foreach ($reservations["results"] as &$reservation)
		{

			if (!empty($reservation['exported']))
			{
				$reservation['exported'] = array(
					'href' => $this->link_to('show', array(
						'ui' => 'completed_reservation_export',
						'id' => $reservation['exported']
					)),
					'label' => (string)$reservation['exported'],
				);
			}
			else
			{
				$reservation['exported'] = array('label' => lang('No'));
			}

			$reservation['reservation_type'] = array(
				'href' => $this->link_to($reservation['reservation_type'] == 'event' ? 'edit' : 'show', array(
					'ui' => $reservation['reservation_type'],
					'id' => $reservation['reservation_id']
				)),
				'label' => lang($reservation['reservation_type']),
			);

			if (isset($reservation['export_file_id']) && !empty($reservation['export_file_id']))
			{
				$reservation['export_file_id'] = array(
					'label' => (string)$reservation['export_file_id'],
					'href' => $this->link_to('show', array(
						'ui' => 'completed_reservation_export_file',
						'id' => $reservation['export_file_id']
					))
				);
			}
			else
			{
				$reservation['export_file_id'] = array('label' => lang("Not Generated"));
			}

			if (empty($reservation['invoice_file_order_id']))
			{
				$reservation['invoice_file_order_id'] = lang("Not Generated");
			}

			$this->db = Db::getInstance();

			if ($reservation['reservation_type']['label'] == 'Arrangement')
			{
				$sql = "select description,contact_name from bb_event where id=" . $reservation['reservation_id'];
				$this->db->limit_query($sql, 0, __LINE__, __FILE__, 1);
				$this->db->next_record();
				$reservation['event_id'] = $reservation['reservation_id'];
				$reservation['description'] = $this->db->f('description', false);
				$reservation['contact_name'] = $this->db->f('contact_name', false);
			}
			elseif ($reservation['reservation_type']['label'] == 'Booking')
			{
				$sql = "select  application_id from bb_booking where id=" . $reservation['reservation_id'];
				$this->db->limit_query($sql, 0, __LINE__, __FILE__, 1);
				$this->db->next_record();
				if (!$this->db->f('application_id', false))
				{
					$reservation['contact_name'] = '';
				}
				else
				{
					$sql = "select  contact_name from bb_application where id=" . $this->db->f('application_id', false);
					$this->db->limit_query($sql, 0, __LINE__, __FILE__, 1);
					$this->db->next_record();
					$reservation['contact_name'] = $this->db->f('contact_name', false);
				}
				$reservation['event_id'] = '';
				$reservation['description'] = '';
			}
			else
			{
				$sql = "select  application_id from bb_allocation where id=" . $reservation['reservation_id'];
				$this->db->limit_query($sql, 0, __LINE__, __FILE__, 1);
				$this->db->next_record();
				if (!$this->db->f('application_id', false))
				{
					$reservation['contact_name'] = '';
				}
				else
				{
					$sql = "select  contact_name from bb_application where id=" . $this->db->f('application_id', false);
					$this->db->limit_query($sql, 0, __LINE__, __FILE__, 1);
					$this->db->next_record();
					$reservation['contact_name'] = $this->db->f('contact_name', false);
				}
				$reservation['event_id'] = '';
				$reservation['description'] = '';
			}
			$reservation['from_'] = substr($reservation['from_'], 0, -3);
			$reservation['to_'] = substr($reservation['to_'], 0, -3);
			$reservation['from_'] = pretty_timestamp($reservation['from_']);
			$reservation['to_'] = pretty_timestamp($reservation['to_']);
			$reservation['customer_type'] = lang($reservation['customer_type']);

			$this->add_current_customer_identifier_info($reservation);

			$reservation['customer_identifier'] = isset($reservation['customer_identifier_label']) ?
				$reservation['customer_identifier_value'] : lang('None');
		}

		$results = $this->jquery_results($reservations);

		return $results;
	}

	protected function add_default_display_data(&$reservation)
	{
		$reservation['reservations_link'] = $this->link_to('index');
		$reservation['edit_link'] = $this->link_to('edit', array('id' => $reservation['id']));

		$reservation['customer_types'] = array_combine($this->bo->get_customer_types(), $this->bo->get_customer_types());

		if ($reservation['season_id'])
		{
			$reservation['season_link'] = $this->link_to('show', array(
				'ui' => 'season',
				'id' => $reservation['season_id']
			));
		}
		else
		{
			unset($reservation['season_id']);
			unset($reservation['season_name']);
		}

		if ($reservation['organization_id'])
		{
			$reservation['organization_link'] = $this->link_to('show', array(
				'ui' => 'organization',
				'id' => $reservation['organization_id']
			));
		}
		else
		{
			unset($reservation['organization_id']);
			unset($reservation['organization_name']);
		}

		if (!empty($reservation['exported']))
		{
			$reservation['exported_link'] = $this->link_to('show', array(
				'ui' => 'completed_reservation_export',
				'id' => $reservation['exported']
			));
		}
		else
		{
			$reservation['exported'] = lang('No');
		}

		if (!empty($reservation['export_file_id']))
		{
			$reservation['export_file_id'] = array(
				'label' => (string)$reservation['export_file_id'],
				'href' => $this->link_to('show', array(
					'ui' => 'completed_reservation_export_file',
					'id' => $reservation['export_file_id']
				))
			);
		}
		else
		{
			$reservation['export_file_id'] = array('label' => lang("Not Generated"));
		}

		if (empty($reservation['invoice_file_order_id']))
		{
			$reservation['invoice_file_order_id'] = lang("Not Generated");
		}

		$reservation['reservation_link'] = $this->link_to($reservation['reservation_type'] == 'event' ? 'edit' : 'show', array(
			'ui' => $reservation['reservation_type'],
			'id' => $reservation['reservation_id']
		));

		$reservation['cancel_link'] = $this->link_to('show', array('id' => $reservation['id']));
		//TODO: Add application_link where necessary
		//$reservation['application_link'] = ?;
	}

	public function show()
	{
		$id = Sanitizer::get_var('id', 'int');
		if (!$id)
		{
			phpgw::no_access('booking', lang('missing id'));
		}
		$reservation = $this->bo->read_single($id);
		if (!$reservation)
		{
			phpgw::no_access('booking', lang('missing entry. Id %1 is invalid', $id));
		}
		$source_reservation = createObject("booking.so{$reservation['reservation_type']}")->read_single($reservation['reservation_id']);
		$reservation['application_id'] = (int)($source_reservation['application_id'] ?? 0);
		$this->add_default_display_data($reservation);
		$this->install_customer_identifier_ui($reservation);
		$show_edit_button = false;
		$building_role = $this->bo->accessable_buildings($this->userSettings['id']);

		if (isset($this->userSettings['apps']['admin']) || in_array($reservation['building_id'], $building_role))
		{
			$show_edit_button = true;
		}

		$reservation['from_'] = pretty_timestamp($reservation['from_']);
		$reservation['to_'] = pretty_timestamp($reservation['to_']);
		$reservation['cancel_link'] = self::link(array('menuaction' => 'booking.uicompleted_reservation.index'));
		$reservation['resources_json'] = json_encode(array_map('intval', $reservation['resources']));

		$tabs = array();
		$tabs['completed_reservation'] = array('label' => lang('Reservation show'), 'link' => '#completed_reservation');
		$active_tab = 'completed_reservation';

		$config = CreateObject('phpgwapi.config', 'booking')->read();

		if (!empty($config['activate_application_articles']))
		{
			$article_bo = createObject('booking.boarticle_mapping');
			$purchase_order = createObject('booking.sopurchase_order')->get_purchase_order(
				$reservation['application_id'], $reservation['reservation_type'], $reservation['reservation_id']
			);
			$reservation['articles'] = $article_bo->completed_reservation_articles(
				$article_bo->get_articles($source_reservation['resources']), $purchase_order['lines'] ?? array()
			);
			$reservation['article_total'] = number_format(array_sum(array_column($reservation['articles'], 'selected_sum')), 2, '.', '');
		}
		elseif ($reservation['application_id'])
		{
			self::add_javascript('booking', 'base', 'hospitality_order_show.js');
		}

		$reservation['tabs'] = phpgwapi_jquery::tabview_generate($tabs, $active_tab);
		self::render_template_xsl('completed_reservation', array(
			'reservation'		 => $reservation,
			'show_edit_button'	 => $show_edit_button,
			'config'			 => $config
		));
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
		$this->extract_customer_identifier($entity);
		return $entity;
	}

	protected function extract_and_validate($defaults = array())
	{
		$entity = $this->extract_form_data($defaults);
		$errors = $this->validate($entity);
		return array($entity, $errors);
	}

	public function edit()
	{
		//TODO: Display hint to user about primary type of customer identifier

		$building_role = $this->bo->accessable_buildings($this->userSettings['id']);
		$reservation = $this->bo->read_single(Sanitizer::get_var('id', 'int'));

		if (!isset($this->userSettings['apps']['admin']) && !in_array($reservation['building_id'], $building_role))
		{
			$this->redirect_to('show', array('id' => Sanitizer::get_var('id', 'int')));
		}

		if (!empty($reservation['export_file_id']))
		{
			//Cannot edit already exported reservation
			$this->redirect_to('show', array('id' => $reservation['id']));
		}

		$_reservation = createObject("booking.so{$reservation['reservation_type']}")->read_single($reservation['reservation_id']);
		$reservation['application_id'] = (int)($_reservation['application_id'] ?? 0);
		$config = CreateObject('phpgwapi.config', 'booking')->read();

		$errors = array();
		if ($_SERVER['REQUEST_METHOD'] == 'POST')
		{
			list($reservation, $errors) = $this->extract_and_validate($reservation);

			if (empty(Sanitizer::get_var('organization_name', 'string', 'POST')))
			{
				$reservation['organization_id'] = null;
			}

			if (Sanitizer::get_var('customer_identifier_type', 'string', 'POST') == 'ssn')
			{
				$reservation['organization_id'] = null;
			}

			if (!$errors)
			{
				$db = Db::getInstance();
				try
				{
					$db->transaction_begin();
					$stmt = $db->prepare('SELECT export_file_id, exported FROM bb_completed_reservation WHERE id = :id FOR UPDATE');
					$stmt->execute(array(':id' => $reservation['id']));
					$locked = $stmt->fetch(PDO::FETCH_ASSOC);
					if (!$locked || !empty($locked['export_file_id']))
					{
						throw new InvalidArgumentException('This reservation has already been exported.');
					}
					$reservation['exported'] = $locked['exported'];
					if (!empty($config['activate_application_articles']))
					{
						$sopurchase_order = createObject('booking.sopurchase_order');
						$articles = createObject('booking.boarticle_mapping')->get_articles($_reservation['resources']);
						$fixed_articles = array_column(array_filter($articles, static function ($article)
						{
							return isset($article['resource_id']);
						}), 'id');
						$total = $sopurchase_order->update_completed_reservation_lines(
							$reservation['application_id'], $reservation['reservation_type'], $reservation['reservation_id'],
							(array)Sanitizer::get_var('selected_articles'), Sanitizer::get_var('order_snapshot', 'string', 'POST'),
							$fixed_articles
						);
						if ($total !== null)
						{
							$reservation['cost'] = $total;
						}
					}

					$receipt = $this->bo->update($reservation);
					if ($reservation['cost'] != $_reservation['cost'])
					{
						$this->add_cost_history($_reservation, lang('cost is set'), $reservation['cost']);
						$_reservation['cost'] = $reservation['cost'];
						createObject("booking.bo{$reservation['reservation_type']}")->update($_reservation);
					}
					if (!empty($locked['exported']))
					{
						$export_id = (int)$locked['exported'];
						$db->query("SELECT id FROM bb_completed_reservation_export WHERE id = {$export_id} FOR UPDATE", __LINE__, __FILE__);
						$db->query("UPDATE bb_completed_reservation_export SET
							total_cost = (SELECT COALESCE(SUM(cost), 0) FROM bb_completed_reservation WHERE exported = {$export_id}),
							total_items = (SELECT COUNT(*) FROM bb_completed_reservation WHERE exported = {$export_id} AND cost > 0)
							WHERE id = {$export_id}", __LINE__, __FILE__);
					}
					if (!$db->transaction_commit())
					{
						throw new RuntimeException('Transaction failed.');
					}
					$this->redirect_to('show', array('id' => $reservation['id']));
				}
				catch (booking_unauthorized_exception $e)
				{
					$db->transaction_abort();
					$errors['global'] = lang('Could not update object due to insufficient permissions');
				}
				catch (InvalidArgumentException $e)
				{
					$db->transaction_abort();
					$errors['global'] = lang($e->getMessage());
				}
				catch (Throwable $e)
				{
					$db->transaction_abort();
					throw $e;
				}
			}
		}

		$tabs = array();
		$tabs['completed_reservation_edit'] = array(
			'label' => lang('Reservation edit'),
			'link' => '#completed_reservation_edit'
		);
		$active_tab = 'completed_reservation_edit';
		$reservation['tabs'] = phpgwapi_jquery::tabview_generate($tabs, $active_tab);
		$reservation['validator'] = phpgwapi_jquery::formvalidator_generate(array(
			'location',
			'date',
			'security',
			'file'
		));

		$this->add_default_display_data($reservation);
		$this->flash_form_errors($errors);
		$this->install_customer_identifier_ui($reservation);

		if (!empty($config['activate_application_articles']))
		{
			phpgwapi_js::getInstance()->validate_file('alertify', 'alertify.min', 'phpgwapi');
			phpgwapi_css::getInstance()->add_external_file('phpgwapi/js/alertify/css/alertify.min.css');
			phpgwapi_css::getInstance()->add_external_file('phpgwapi/js/alertify/css/themes/bootstrap.min.css');
			self::add_javascript('booking', 'base', 'purchase_order_edit.js');
			self::add_javascript('phpgwapi', 'dateformatter', 'dateformatter.js');
		}
		self::add_javascript('booking', 'base', 'completed_reservation_edit.js');

		$reservation['resources_json'] = json_encode(array_map('intval', $_reservation['resources']));

		self::render_template_xsl('completed_reservation_edit', array(
			'reservation'	 => $reservation,
			'tax_code_list'	 => json_encode(execMethod('booking.bogeneric.read', array('location_info' => array('type' => 'tax', 'order' => 'id')))),
			'config'		 => $config
		));
	}

	protected function add_cost_history(&$reservation, $comment = '', $cost = '0.00')
	{
		if (!$comment)
		{
			$comment = lang('cost is set');
		}

		$reservation['costs'][] = array(
			'time' => 'now',
			'author' => $this->current_account_fullname(),
			'comment' => $comment,
			'cost' => (float)$cost
		);
	}
}
