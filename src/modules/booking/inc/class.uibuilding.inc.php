<?php

use App\modules\phpgwapi\services\Settings;
use App\modules\phpgwapi\services\Translation;
use App\modules\phpgwapi\controllers\Accounts\Accounts;

phpgw::import_class('booking.uicommon');
phpgw::import_class('booking.uidocument_building');
phpgw::import_class('booking.uipermission_building');


class booking_uibuilding extends booking_uicommon
{

	public $public_functions = array(
		'index'					 => true,
		'query'					 => true,
		'active'				 => true,
		'add'					 => true,
		'show'					 => true,
		'edit'					 => true,
		'schedule'				 => true,
		'properties'			 => true,
		'toggle_show_inactive'	 => true,
		'find_buildings_used_by' => true,
	);
	protected $module;
	var $user_id, $bo_booking, $activity_bo, $fields, $display_name;

	public function __construct()
	{
		parent::__construct();

		//self::process_booking_unauthorized_exceptions();
		$this->user_id			 = Sanitizer::get_var('user_id', 'int');

		$this->bo										 = CreateObject('booking.bobuilding');
		$this->bo_booking								 = CreateObject('booking.bobooking');
		$this->activity_bo								 = CreateObject('booking.boactivity');
		self::set_active_menu('booking::buildings::buildings');
		$this->fields									 = array(
			'name'					 => 'string',
			'homepage'				 => 'url',
			'description_json'		 => 'html',
			'short_description'		 => 'string',
			'opening_hours'			 => 'html',
			'email'					 => 'email',
			'tilsyn_name'			 => 'string',
			'tilsyn_email'			 => 'email',
			'tilsyn_phone'			 => 'string',
			'tilsyn_name2'			 => 'string',
			'tilsyn_email2'			 => 'email',
			'tilsyn_phone2'			 => 'string',
			'street'				 => 'string',
			'zip_code'				 => 'string',
			'city'					 => 'string',
			'district'				 => 'string',
			'phone'					 => 'string',
			'active'				 => 'int',
			'location_code'			 => 'string',
			'deactivate_application' => 'int',
			'deactivate_calendar'	 => 'int',
			'deactivate_sendmessage' => 'int',
			'extra_kalendar'		 => 'string',
			// 'string', not 'int': an 'int' field turns an emptied field into 0 (sobuilding maps '' to NULL)
			'banedagbok_venue_unit_id' => 'string',
			'calendar_text'			 => 'string',
			'activity_id'			 => 'int',
			'cadastral_type' 			 => 'string',
			'municipality_id' 			 => 'int',
			'building_number' 			 => 'int',
			'gnr' 			 => 'int',
			'bnr' 			 => 'int',
			'fnr' 			 => 'int',
			'snr' 			 => 'int',
		);
		$this->module									 = "booking";
		$this->display_name								 = lang('building');
		Settings::getInstance()->update('flags', ['app_header' => lang('booking') . "::{$this->display_name}"]);
	}

	/**
	 * The courts posted by the court table on the edit form (part of GH issue 1583), or null when it posted none.
	 *
	 * The table posts the marker banedagbok_court_links_posted, the venue it was rendered for
	 * (banedagbok_court_links_venue, empty for a building without one) and, per court, banedagbok_court_links[n][court]
	 * and banedagbok_court_links[n][resource_ids][]. Without the marker the links are left as they are.
	 */
	private function read_posted_banedagbok_courts()
	{
		if (!Sanitizer::get_var('banedagbok_court_links_posted', 'bool', 'POST', false))
		{
			return null;
		}

		$posted = Sanitizer::get_var('banedagbok_court_links', 'string', 'POST', array());
		$courts = array();
		foreach (is_array($posted) ? $posted : array() as $entry)
		{
			// Element by element: only the court and its resource ids are read.
			$courts[] = array(
				'court'			 => is_array($entry) && isset($entry['court']) ? $entry['court'] : null,
				'resource_ids'	 => is_array($entry) && isset($entry['resource_ids']) ? $entry['resource_ids'] : array(),
			);
		}
		return $courts;
	}

	/**
	 * The links to an earlier venue that are marked for deletion in the court table: the keys it posts in
	 * banedagbok_court_links_delete[], next to the marker (BanedagbokCourtLinkRepository::linkKey).
	 */
	private function read_posted_banedagbok_deletions()
	{
		return Sanitizer::get_var('banedagbok_court_links_posted', 'bool', 'POST', false)
			? (array)Sanitizer::get_var('banedagbok_court_links_delete', 'string', 'POST', array())
			: array();
	}

	/**
	 * The rows to store for the posted courts, or null when none are to be written. The set is refused as a whole, and
	 * the whole save with it, when a court has no name or too long a name, a resource is not in the building or has a
	 * venue of its own, or there is no venue to link the courts of.
	 */
	private function prepare_banedagbok_court_links($building_id, $venue_unit_id, array $courts, array &$errors)
	{
		$links = (new \App\modules\booking\repositories\BanedagbokCourtLinkRepository())->prepareLinks((int)$building_id, $courts);
		if ($links === null || ($links !== array() && empty($venue_unit_id)))
		{
			$errors['banedagbok_court_links'] = lang('banedagbok_building_court_links_invalid');
			return null;
		}
		return empty($venue_unit_id) ? null : $links;
	}

	/**
	 * The court table on the edit form: the saved links, or the courts and the deletions as posted when the save was
	 * refused, so nothing the user chose is lost. building_banedagbok.js adds the venue's other courts, from the Next
	 * client's courts route.
	 */
	private function get_banedagbok_court_table($building_id, $venue_unit_id, $may_write, $posted_courts, array $deletions, $error)
	{
		$repository = new \App\modules\booking\repositories\BanedagbokCourtLinkRepository();
		return array(
			'building_id'	 => (int)$building_id,
			'venue_unit_id'	 => (string)$venue_unit_id,
			'may_write'		 => $may_write ? 1 : 0,
			'error'			 => (string)$error,
		) + \App\modules\booking\helpers\BanedagbokCourtTable::build(
			$repository->allLinks((int)$building_id),
			$repository->buildingResources((int)$building_id),
			$posted_courts,
			$deletions
		);
	}

	/**
	 * Writes the edit form: the building, its cadastral reference and its court links ($court_links for
	 * $courts_venue_unit_id, null for none), and deletes the links to an earlier venue marked in $deletions. False, with
	 * nothing written, when one of those may not be deleted.
	 *
	 * With court links or deletions the save is one transaction. Without, update() runs in its own as it always has: it
	 * ends the request for a user who may not write the building.
	 */
	private function save_building(array $building, array $deletions, $courts_venue_unit_id, $court_links)
	{
		$db = \App\Database\Db::getInstance();
		$repository = new \App\modules\booking\repositories\BanedagbokCourtLinkRepository();
		if ($deletions || $court_links !== null)
		{
			$db->transaction_begin();
		}
		try
		{
			$venue_being_saved = empty($building['banedagbok_venue_unit_id']) ? null : (int)$building['banedagbok_venue_unit_id'];
			if ($deletions && !$repository->deleteStale((int)$building['id'], $venue_being_saved, $deletions))
			{
				$db->transaction_abort();
				return false;
			}
			$this->bo->update($building);
			$this->save_cadastral_reference($building['id'], $building['cadastral_reference']);
			if ($court_links !== null)
			{
				$repository->replaceForVenue((int)$building['id'], (int)$courts_venue_unit_id, $court_links);
			}
			$db->transaction_commit();
		}
		catch (\Throwable $e)
		{
			$db->transaction_abort();
			throw $e;
		}
		return true;
	}

	private function get_cadastral_reference($building_id)
	{
		return $this->bo->get_cadastral_reference($building_id);
	}

	private function save_cadastral_reference($building_id, $reference)
	{
		$this->bo->save_cadastral_reference($building_id, $reference);
	}

	public function properties()
	{
		$q		 = Sanitizer::get_var('query', 'string', 'REQUEST', null);
		$type_id = count(explode('-', $q));
		$so		 = CreateObject('property.solocation');
		$ret	 = $so->read(array('type_id' => $type_id, 'query' => $q));
		foreach ($ret as &$r)
		{
			$name = array();
			for ($i = 1; $i <= $type_id; $i++)
			{
				$name[] = $r['loc' . $i . '_name'];
			}
			$r['name']	 = $r['location_code'] . ' (' . join(', ', $name) . ')';
			$r['id']	 = $r['location_code'];
		}
		$locations = array('results' => $ret, 'total_results' => count($ret));
		return $this->yui_results($locations);
	}

	public function find_buildings_used_by()
	{
		if (!Sanitizer::get_var('phpgw_return_as') == 'json')
		{
			return;
		}

		if (($organization_id = Sanitizer::get_var('organization_id', 'int', 'REQUEST', null)))
		{
			$buildings = $this->bo->find_buildings_used_by($organization_id);
			array_walk($buildings["results"], array($this, "_add_links"), "bookingfrontend.uibuilding.show");
			return $this->yui_results($buildings);
		}

		return $this->yui_results(null);
	}

	public function index()
	{
		if (Sanitizer::get_var('phpgw_return_as') == 'json')
		{
			return $this->query();
		}
		phpgwapi_jquery::load_widget('select2');

		$data = array(
			'datatable_name' => $this->display_name,
			'form'			 => array(
				'toolbar' => array(
					'item' => array(
						//							array(
						//								'label'	 => lang('toggle show inactive'),
						//								'type'	 => 'link',
						//								'value'	 => $_SESSION['showall'] ? lang('Show only active') : lang('Show all'),
						//								'href'	 => self::link(array('menuaction' => $this->url_prefix . '.toggle_show_inactive'))
						//							),
					)
				),
			),
			'datatable'		 => array(
				'source' => self::link(array(
					'menuaction'		 => $this->module . '.uibuilding.index',
					'phpgw_return_as'	 => 'json'
				)),
				'field'	 => array(
					array(
						'key'	 => 'id',
						'label'	 => lang('id'),
					),
					array(
						'key'		 => 'name',
						'label'		 => lang('Building'),
						'formatter'	 => 'JqueryPortico.formatLink'
					),
					array(
						'key'	 => 'activity_name',
						'label'	 => lang('Activity')
					),
					array(
						'key'	 => 'street',
						'label'	 => lang('Street'),
					),
					array(
						'key'	 => 'zip_code',
						'label'	 => lang('Zip code'),
					),
					array(
						'key'	 => 'city',
						'label'	 => lang('Postal City'),
					),
					array(
						'key'	 => 'location_code',
						'label'	 => lang('location code'),
					),
					array(
						'key'	 => 'district',
						'label'	 => lang('District'),
					),
					array(
						'key'	 => 'active',
						'label'	 => lang('Active'),
					),
					array(
						'key'	 => 'link',
						'hidden' => true
					)
				)
			)
		);

		$data['datatable']['actions'][] = array(
			'my_name'	 => 'toggle_inactive',
			'className'	 => 'save',
			'type'		 => 'custom',
			'statustext' => $_SESSION['showall'] ? lang('Show only active') : lang('Show all'),
			'text'		 => $_SESSION['showall'] ? lang('Show only active') : lang('Show all'),
			'custom_code'	 => 'window.open("' . self::link(array('menuaction' => $this->url_prefix . '.toggle_show_inactive')) . '", "_self");',
		);
		if ($this->bo->allow_create())
		{
			$data['datatable']['new_item'] = self::link(array('menuaction' => $this->module . '.uibuilding.add'));
		}

		$filters = $this->_get_filters();

		foreach ($filters as $filter)
		{
			$data['form']['toolbar']['item'][] = $filter;
		}

		self::render_template_xsl('datatable2', $data);
	}

	private function _get_user_list($selected)
	{
		$selected = $selected ? abs($selected) : null;
		//			$users = $this->bo->so->get_user_list();
		$users = createObject('booking.sopermission_building')->get_user_list();
		$accounts_obj = new Accounts();

		$user_list		 = array();
		$selected_found	 = false;
		foreach ($users as $user)
		{
			$user_list[] = array(
				'id'		 => $user['id'],
				'name'		 => $user['name'],
				'selected'	 => $user['id'] == $selected ? 1 : 0
			);

			if (!$selected_found)
			{
				$selected_found = $user['id'] == $selected ? true : false;
			}
		}
		if ($selected && !$selected_found)
		{
			$user_list[] = array(
				'id'		 => $selected,
				'name'		 => $accounts_obj->get($selected)->__toString(),
				'selected'	 => 1
			);
		}
		return $user_list;
	}

	private function _get_filters()
	{
		$values_combo_box	 = array();
		$combos				 = array();


		$filter_tts_assigned_to_me = true;

		$values_combo_box[0] = $this->_get_user_list($this->user_id);
		array_unshift($values_combo_box[0], array(
			'id'		 => -1 * $this->userSettings['account_id'],
			'name'		 => lang('my assigned buildings'),
			'selected'	 => ((int)$this->user_id < 0 || (int)$filter_tts_assigned_to_me == 1) ? 1 : 0
		));

		//			array_unshift($values_combo_box[0], array('id' => '', 'name' => lang('assigned to')));
		$combos[] = array(
			'type'		 => 'filter',
			'multiple'	 => 'true',
			'name'		 => 'filter_user_id',
			'extra'		 => '',
			'text'		 => lang('case officer'),
			'list'		 => $values_combo_box[0]
		);

		return $combos;
	}

	public function query()
	{

		$filter_part_of_town_id = Sanitizer::get_var('filter_part_of_town_id');
		if ($filter_part_of_town_id && preg_match("/,/", $filter_part_of_town_id))
		{
			$_REQUEST['filter_part_of_town_id'] = explode(',', $filter_part_of_town_id);
		}
		$buildings = $this->bo->read();
		foreach ($buildings['results'] as &$building)
		{
			$building['link'] = $this->link(array(
				'menuaction' => $this->module . '.uibuilding.show',
				'id'		 => $building['id']
			));
			#				$building['active'] = $building['active'] ? lang('Active') : lang('Inactive');
		}
		return $this->jquery_results($buildings);
	}

	public function add()
	{
		$errors = array();
		if ($_SERVER['REQUEST_METHOD'] == 'POST')
		{
			$building			 = extract_values($_POST, $this->fields);
			$building['active']	 = '1';
			$errors				 = $this->bo->validate($building);
			if (!$errors)
			{
				$receipt = $this->bo->add($building);

				// Invalidate Next.js caches (server-side + client-side via WebSocket)
				if (class_exists('\App\modules\bookingfrontend\services\CacheService'))
				{
					$cache = new \App\modules\bookingfrontend\services\CacheService();
					$cache->invalidateBuilding((int)$receipt['id']);
				}

				self::redirect(array('menuaction' => 'booking.uibuilding.show', 'id' => $receipt['id']));
			}
		}
		$this->flash_form_errors($errors);
		$building['buildings_link']	 = self::link(array('menuaction' => 'booking.uibuilding.index'));
		$building['cancel_link']	 = self::link(array('menuaction' => 'booking.uibuilding.index'));
		$activity_data				 = $this->activity_bo->get_top_level();

		$translation = Translation::getInstance();

		$_langs = $translation->get_installed_langs();
		$langs = array();

		foreach ($_langs as $key => $name)	// if we have a translation use it
		{
			$trans = mb_convert_case(lang($name), MB_CASE_LOWER);
			$langs[] = array(
				'lang' => $key,
				'name' => $trans != "!$name" ? $trans : $name,
				'description' => !empty($building['description_json'][$key]) ? $building['description_json'][$key] : '',
				'short_description' => !empty($building['short_description'][$key]) ? $building['short_description'][$key] : ''
			);

			self::rich_text_editor(array("field_description_json_{$key}"));
		}

		phpgwapi_jquery::load_widget('autocomplete');
		self::rich_text_editor(array('field_opening_hours'));

		$tabs			 = array();
		$tabs['generic'] = array('label' => lang('new building'), 'link' => '#building_form');
		$active_tab		 = 'generic';

		$building['tabs']		 = phpgwapi_jquery::tabview_generate($tabs, $active_tab);
		$building['validator']	 = phpgwapi_jquery::formvalidator_generate(array(
			'location',
			'date', 'security', 'file'
		));

		self::add_javascript('booking', 'base', 'building.add.js');
		self::render_template_xsl('building_form', array(
			'building'		 => $building,
			'activitydata'	 => $activity_data,
			'langs'			 => $langs,
			'new_form'		 => true
		));
	}

	public function edit()
	{
		Settings::getInstance()->update('flags', ['allow_html_image' => true, 'allow_html_iframe' => true]);

		$id													 = Sanitizer::get_var('id', 'int');
		if (!$id)
		{
			phpgw::no_access('booking', lang('missing id'));
		}
		$building = $this->bo->read_single($id);

		if (!$building)
		{
			phpgw::no_access('booking', lang('missing entry. Id %1 is invalid', $id));
		}

		$building['id']						 = $id;
		$building['cadastral_reference'] = $this->get_cadastral_reference($id);
		$building['buildings_link']			 = self::link(array('menuaction' => 'booking.uibuilding.index'));
		$building['cancel_link']			 = self::link(array(
			'menuaction' => 'booking.uibuilding.show',
			'id'		 => $building['id']
		));
		$building['top-nav-bar-buildings']	 = lang('Buildings');
		$config								 = CreateObject('phpgwapi.config', 'booking');
		$config->read();

		if ($config->config_data['extra_schedule'] == 'yes')
		{
			$building['extra'] = 1;
		}
		else
		{
			$building['extra'] = 0;
		}

		$saved_venue_unit_id = $building['banedagbok_venue_unit_id'] ?? null;
		// The court links are written only by a user who may write the venue field.
		$may_write_venue = !empty($building['permission']['write']['banedagbok_venue_unit_id']);
		$posted_courts = null;
		$deletions = array();

		$errors = array();
		if ($_SERVER['REQUEST_METHOD'] == 'POST')
		{
			$building = array_merge($building, extract_values($_POST, $this->fields));

			$building['cadastral_reference'] = array(
				'cadastral_type' => $building['cadastral_type'] ?? '',
				'municipality_id' => $building['municipality_id'] ?? '',
				'building_number' => $building['building_number'] ?? '',
				'gnr' => $building['gnr'] ?? '',
				'bnr' => $building['bnr'] ?? '',
				'fnr' => $building['fnr'] ?? '',
				'snr' => $building['snr'] ?? '',
			);
			foreach (array('municipality_id', 'building_number', 'gnr', 'bnr', 'fnr', 'snr') as $field)
			{
				if ((int)$building['cadastral_reference'][$field] === 0)
				{
					$building['cadastral_reference'][$field] = '';
				}
			}
			$has_cadastral_reference = false;
			foreach ($building['cadastral_reference'] as $value)
			{
				if ($value !== null && $value !== '')
				{
					$has_cadastral_reference = true;
					break;
				}
			}

			$errors = $this->bo->validate($building);
			if ($has_cadastral_reference
				&& (!$building['municipality_id'] || !in_array(strtoupper($building['cadastral_type']), array('BUILDING', 'FACILITY'), true)))
			{
				$errors['cadastral_reference'] = lang('Cadastral type and municipality are required');
			}

			$court_links = null;
			$courts_venue_unit_id = null;
			$posted_courts = $may_write_venue ? $this->read_posted_banedagbok_courts() : null;
			$deletions = $may_write_venue ? $this->read_posted_banedagbok_deletions() : array();
			if ($posted_courts !== null)
			{
				// The courts belong to the venue the form was rendered with. It is not the saved one when somebody else
				// has changed the building's venue since. Rendered without a venue (''), the form had no courts, and
				// the links of a venue the building has got since are not its to replace.
				$courts_venue_unit_id = Sanitizer::get_var('banedagbok_court_links_venue', 'string', 'POST');
				if ($courts_venue_unit_id !== '' && !\App\modules\booking\helpers\BanedagbokVenueUnitId::isValid($courts_venue_unit_id))
				{
					$courts_venue_unit_id = $saved_venue_unit_id;
				}
				$court_links = $this->prepare_banedagbok_court_links($id, $courts_venue_unit_id, $posted_courts, $errors);
				if ((int)$courts_venue_unit_id !== (int)$saved_venue_unit_id)
				{
					$posted_courts = null; // not courts of the venue a refused form is shown with
				}
			}

			if (!$errors && !$this->save_building($building, $deletions, $courts_venue_unit_id, $court_links))
			{
				$errors['banedagbok_court_links'] = lang('banedagbok_building_court_links_delete_refused');
			}

			if (!$errors)
			{
				// Invalidate Next.js caches (server-side + client-side via WebSocket): after the save, so Next reads
				// the new links.
				if (class_exists('\App\modules\bookingfrontend\services\CacheService'))
				{
					$cache = new \App\modules\bookingfrontend\services\CacheService();
					$cache->invalidateBuilding((int)$id);
				}

				self::redirect(array('menuaction' => 'booking.uibuilding.show', 'id' => $id));
			}
		}
		$activity_data = $this->activity_bo->get_top_level();
		foreach ($activity_data as $acKey => $acValue)
		{
			$activity_data[$acKey]['activity_id'] = $building['activity_id'];
		}

		$this->flash_form_errors($errors);

		$translation = Translation::getInstance();
		$_langs = $translation->get_installed_langs();
		$langs = array();

		foreach ($_langs as $key => $name)	// if we have a translation use it
		{
			$trans = mb_convert_case(lang($name), MB_CASE_LOWER);
			$langs[] = array(
				'lang' => $key,
				'name' => $trans != "!$name" ? $trans : $name,
				'description' => !empty($building['description_json'][$key]) ? $building['description_json'][$key] : '',
				'short_description' => !empty($building['short_description'][$key]) ? $building['short_description'][$key] : ''
			);

			self::rich_text_editor(array("field_description_json_{$key}"));
		}

		phpgwapi_jquery::load_widget('autocomplete');
		phpgwapi_jquery::load_widget('select2');
		self::rich_text_editor(array('field_description', 'field_opening_hours'));

		$tabs			 = array();
		$tabs['generic'] = array('label' => lang('Building Edit'), 'link' => '#building_form');
		$active_tab		 = 'generic';

		$building['tabs']		 = phpgwapi_jquery::tabview_generate($tabs, $active_tab);
		$building['validator']	 = phpgwapi_jquery::formvalidator_generate(array(
			'location',
			'date', 'security', 'file'
		));

		self::add_javascript('booking', 'base', 'building.add.js');
		self::add_javascript('booking', 'base', 'building_banedagbok.js');
		self::render_template_xsl('building_form', array(
			'building'	   => $building,
			'activitydata' => $activity_data,
			'langs'		   => $langs,
			'banedagbok_courts' => $this->get_banedagbok_court_table(
				$id, $saved_venue_unit_id, $may_write_venue, $posted_courts, $deletions, $errors['banedagbok_court_links'] ?? ''
			)
		));
	}

	public function show()
	{
		$id = Sanitizer::get_var('id', 'int');
		if (!$id)
		{
			phpgw::no_access('booking', lang('missing id'));
		}
		$building = $this->bo->read_single($id);
		if (!$building)
		{
			phpgw::no_access('booking', lang('missing entry. Id %1 is invalid', $id));
		}
		$building['cadastral_reference'] = $this->get_cadastral_reference($id);
		$userlang = $this->userSettings['preferences']['common']['lang'];
		$building['description']		 = isset($building['description_json'][$userlang]) ? $building['description_json'][$userlang] : '';
		$building['short_description_text'] = isset($building['short_description'][$userlang]) ? $building['short_description'][$userlang] : '';
		$building['buildings_link']		 = self::link(array('menuaction' => 'booking.uibuilding.index'));
		$building['edit_link']			 = self::link(array(
			'menuaction' => 'booking.uibuilding.edit',
			'id'		 => $building['id']
		));
		$building['schedule_link']		 = self::link(array(
			'menuaction' => 'booking.uibuilding.schedule',
			'id'		 => $building['id']
		));
		$building['cancel_link']		 = self::link(array('menuaction' => 'booking.uibuilding.index'));
		$building['message_link']		 = self::link(array(
			'menuaction'	 => 'booking.uisystem_message.edit',
			'building_id'	 => $building['id']
		));
		$building['add_document_link']	 = booking_uidocument::generate_inline_link('building', $building['id'], 'add');
		$building['add_permission_link'] = booking_uipermission::generate_inline_link('building', $building['id'], 'add');
		$building['location_link']		 = self::link(array(
			'menuaction'	 => 'property.uilocation.view',
			'location_code'	 => $building['location_code']
		));
		if (trim($building['homepage']) != '' && !preg_match("/^http|https:\/\//", trim($building['homepage'])))
		{
			$building['homepage'] = 'http://' . $building['homepage'];
		}

		$tabs			 = array();
		$tabs['generic'] = array('label' => lang('Building Show'), 'link' => '#building_show');
		$active_tab		 = 'generic';

		$building['tabs'] = phpgwapi_jquery::tabview_generate($tabs, $active_tab);

		self::render_template_xsl('building', array('building' => $building));
	}

	public function schedule()
	{
		$building = $this->bo->get_schedule(Sanitizer::get_var('id', 'int'), "booking.uibuilding");

		Settings::getInstance()->update('flags', ['app_header' => lang('booking') . "::{$building['name']}"]);

		$building['cancel_link']	 = self::link(array(
			'menuaction' => 'booking.uibuilding.show',
			'id'		 => $building['id']
		));
		$building['datasource_url']	 = self::link(array(
			'menuaction'		 => 'booking.uibooking.building_schedule',
			'building_id'		 => $building['id'],
			'phpgw_return_as'	 => 'json',
		));
		self::add_javascript('booking', 'base', 'schedule.js');
		phpgwapi_jquery::load_widget("datepicker");
		phpgwapi_jquery::load_widget('select2');

		$building['picker_img'] = $this->phpgwapi_common->image('phpgwapi', 'cal');

		$tabs			 = array();
		$tabs['generic'] = array('label' => lang('Building Schedule'), 'link' => '#building_schedule');
		$active_tab		 = 'generic';

		$building['tabs'] = phpgwapi_jquery::tabview_generate($tabs, $active_tab);

		$resource_so = CreateObject('booking.soresource');
		$resources = $resource_so->read(array('results' => 'all', 'filters' => array(
			'active' => 1, 'building_id' => $building['id']
		)));

		$resource_list = array();

		if ($resources['results'])
		{
			foreach ($resources['results'] as $resource)
			{
				$resource_list[] = array('id' => $resource['id'], 'name' => $resource['name']);
			}
		}

		$building['resource_list'] = array('options' => $resource_list);

		self::render_template_xsl('building_schedule', array('building' => $building));
	}
}
