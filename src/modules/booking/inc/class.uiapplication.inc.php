<?php

use App\modules\phpgwapi\services\Settings;
use App\modules\phpgwapi\controllers\Accounts\Accounts;
use App\modules\phpgwapi\security\Sessions;
use App\modules\phpgwapi\services\Cache;
use App\Database\Db;
use App\modules\phpgwapi\security\Acl;
use App\modules\bookingfrontend\helpers\UserHelper;
use App\modules\phpgwapi\models\ServerSettings;
use App\modules\booking\services\EmailService;
use App\modules\booking\repositories\ApplicationRepository;


phpgw::import_class('booking.uicommon');
phpgw::import_class('booking.account_helper');

phpgw::import_class('booking.uidocument_building');
phpgw::import_class('booking.uipermission_building');
phpgw::import_class('booking.sobuilding');
phpgw::import_class('booking.boapplication');

//	phpgw::import_class('phpgwapi.uicommon_jquery');

class booking_uiapplication extends booking_uicommon
{

	const COMMENT_TYPE_OWNERSHIP = 'ownership';
	const ORGNR_SESSION_KEY = 'orgnr';

	public $public_functions	 = array(
		'index'						 => true,
		'query'						 => true,
		'bulk_assign'				 => true,
		'add'						 => true,
		'confirm'					 => true,
		'show'						 => true,
		'edit'						 => true,
		'associated'				 => true,
		'toggle_show_inactive'		 => true,
		'custom_fields_example'		 => true,
		'export_pdf'				 => true,
		'add_comment_to_application' => true,
		'payments'					 => true,
		'cancel_payment'			 => true,
		'refund_payment'			 => true,
		'get_purchase_order'		 => true,
		'articles'					 => true,
		'delete'					 => true,
		'get_activity_data'			 => true,
		'get_applications'			 => true,
		'check_collision_for_deny_resources' => true,
		'archive_as_rejected'			 => true,
		'archive_as_accepted'			 => true,
	);
	protected $customer_id,
		$default_module = 'bookingfrontend',
		$module;
	protected $application_bo;
	protected $building_so;
	protected $errors = array();
	private $acl_delete;
	private $acl_edit;
	protected $combine_applications = false;
	var $event_bo, $activity_bo, $audience_bo, $assoc_bo, $agegroup_bo, $resource_bo, $building_bo, $organization_bo,
		$document_building, $document_resource, $fields, $display_name, $accounts_obj, $sessions;

	public function __construct()
	{
		parent::__construct();

		phpgwapi_jquery::load_widget('autocomplete');

		$this->set_module();
		//			Analizar esta linea self::process_booking_unauthorized_exceptions();
		$this->bo				 = CreateObject('booking.boapplication');
		$this->customer_id		 = CreateObject('booking.customer_identifier');
		$this->event_bo			 = CreateObject('booking.boevent');
		$this->activity_bo		 = CreateObject('booking.boactivity');
		$this->audience_bo		 = CreateObject('booking.boaudience');
		$this->assoc_bo			 = new booking_boapplication_association();
		$this->agegroup_bo		 = CreateObject('booking.boagegroup');
		$this->resource_bo		 = CreateObject('booking.boresource');
		$this->building_bo		 = CreateObject('booking.bobuilding');
		$this->organization_bo	 = CreateObject('booking.boorganization');
		$this->document_building = CreateObject('booking.bodocument_building');
		$this->document_resource = CreateObject('booking.bodocument_resource');
		$this->building_so		 = new booking_sobuilding();
		$this->application_bo	 = new booking_boapplication();
		$this->acl_delete		 = $this->acl->check('.application', ACL_DELETE, 'booking');
		$this->acl_edit			 = $this->acl->check('.application', ACL_EDIT, 'booking');

		$this->accounts_obj		 = new Accounts();
		$this->sessions			 = Sessions::getInstance();

		// Enable combine_applications for test environments
		$serverSettings = ServerSettings::getInstance(true);
		$this->combine_applications = $serverSettings->booking_config->combined_applications_mode;

		// Allow route parameter to disable combined applications
		$disable_combined = Sanitizer::get_var('disable_combined', 'bool', 'REQUEST', false);
		if ($disable_combined)
		{
			$this->combine_applications = false;
		}

		self::set_active_menu('booking::applications::applications');
		$this->fields = array(
			'formstage' => 'string',
			'name' => 'string',
			'organizer' => 'string',
			'homepage' => 'string',
			'description' => 'string',
			'equipment' => 'string',
			'resources' => 'string',
			'activity_id' => 'string',
			'building_id' => 'string',
			'building_name' => 'string',
			'contact_name' => 'string',
			'contact_email' => 'string',
			'contact_phone' => 'string',
			'audience' => 'string',
			'active' => 'string',
			'accepted_documents' => 'string',
			'responsible_street' => 'string',
			'responsible_zip_code' => 'string',
			'responsible_city' => 'string',
			'agreement_requirements' => 'html',
			'customer_organization_id' => 'string',
			'customer_organization_name' => 'string',
			'customer_identifier_type' => 'string',
			'parent_id' => 'int',
			'recurring_info' => 'string',
		);

		$this->display_name = lang('application');
		$this->flags['app_header'] = lang('booking') . "::{$this->display_name}";
		Settings::getInstance()->update('flags', ['app_header' => $this->flags['app_header']]);
	}

	/**
	 * Get the combine_applications setting
	 * @return bool
	 */
	public function get_combine_applications()
	{
		return $this->combine_applications;
	}

	public function get_applications()
	{
		if (!$this->acl->check('.application', ACL_READ, 'booking'))
		{
			phpgw::no_access();
		}
		$ssn =  Sanitizer::get_var('ssn', 'string');
		$application_data = CreateObject('booking.souser')->get_applications($ssn);
		return $application_data;
	}


	// --- SIGURD::START EXAMPLE -- //

	/**
	 * Example on how to retrieve custom fields organized in nested groups
	 */
	public function custom_fields_example()
	{
		$this->flags['xslt_app'] = false;
		Settings::getInstance()->update('flags', ['xslt_app' => false]);

		$locations = $this->locations->get_locations($grant = false, 'booking', $allow_c_attrib = true, $allow_c_functions = false);
		echo "Available locations within Booking:</br>";

		foreach ($locations as $location => $name)
		{
			if (!preg_match('/(^.application|^.resource)/i', $location))
			{
				continue;
			}

			echo "<b>{$location}::{$name}:</b></br>";
			echo "Custom fields:</br>";

			// THIS ONE IS WHAT YOU WANT
			$organized_fields = $this->get_attributes($location);

			$url_acl = self::link(array(
				'menuaction' => 'preferences.uiadmin_acl.list_acl',
				'acl_app' => 'booking',
				'module' => $location,
				'cat_id' => 'groups'
			));
			$url_groups = self::link(array(
				'menuaction' => 'admin.ui_custom.list_attribute_group',
				'appname' => 'booking',
				'location' => $location,
				'menu_selection' => 'booking::settings::custom_field_groups'
			));
			$url_fields = self::link(array(
				'menuaction' => 'admin.ui_custom.list_attribute',
				'appname' => 'booking',
				'location' => $location,
				'menu_selection' => 'booking::settings::custom_field_groups'
			));

			if (count($organized_fields) > 1)
			{
				_debug_array($organized_fields);
				echo "<a href='{$url_groups}'>Make more groups here</a></br>";
				echo "<a href='{$url_fields}'>And fields here</a></br>";
			}
			else
			{
				echo "No custom fields is defined... yet..</br>";
				echo "<a href='{$url_acl}'>Define your acl rights here</a></br>";
				echo "<a href='{$url_groups}'>Make groups here</a></br>";
				echo "<a href='{$url_fields}'>And fields here</a></br>";
			}
		}
	}

	/**
	 *
	 * @param type $location
	 * @return  array the grouped attributes
	 */
	private function get_attributes($location)
	{
		$appname = 'booking';
		$custom_fields = createObject('phpgwapi.custom_fields');
		$attributes = $custom_fields->find($appname, $location, 0, '', 'ASC', 'attrib_sort', true, true);
		return $this->get_attribute_groups($appname, $location, $attributes);
	}

	/**
	 * Arrange attributes within groups
	 *
	 * @param string  $location    the name of the location of the attribute
	 * @param array   $attributes  the array of the attributes to be grouped
	 *
	 * @return array the grouped attributes
	 */
	private function get_attribute_groups($appname, $location, $attributes = array())
	{
		$custom_fields = createObject('phpgwapi.custom_fields');
		return $custom_fields->get_attribute_groups($appname, $location, $attributes);
	}

	// --- END EXAMPLE -- //

	protected function set_module($module = null)
	{
		$this->module = is_string($module) ? $module : $this->default_module;
	}

	public function get_module()
	{
		return $this->module;
	}

	protected function is_assigned_to_current_user(&$application)
	{
		$current_account_id = $this->current_account_id();
		if (empty($current_account_id) || !isset($application['case_officer_id']))
		{
			return false;
		}
		return $application['case_officer_id'] == $current_account_id;
	}

	protected function check_application_assigned_to_current_user(&$application)
	{
		if (!$this->is_assigned_to_current_user($application))
		{
			throw new booking_unauthorized_exception('write', 'current user is not assigned to application');
		}

		return true;
	}

	protected function assign_to_current_user(&$application)
	{
		$current_account_id = $this->current_account_id();

		if (
			!empty($current_account_id) && is_array($application) &&
			!isset($application['case_officer_id']) || $application['case_officer_id'] != $current_account_id
		)
		{
			$application['case_officer_id'] = $current_account_id;
			$this->add_ownership_change_comment($application, sprintf(lang("User '%s' was assigned"), $this->current_account_fullname()));

			// Handle related applications (for combined applications)
			if ($this->combine_applications)
			{
				$related_info = $this->bo->so->get_related_applications($application['id']);
				if (!empty($related_info['application_ids']))
				{
					foreach ($related_info['application_ids'] as $related_app_id)
					{
						if ($related_app_id != $application['id'])
						{
							$related_app = $this->bo->read_single($related_app_id);
							if ($related_app && (!isset($related_app['case_officer_id']) || $related_app['case_officer_id'] != $current_account_id))
							{
								$related_app['case_officer_id'] = $current_account_id;
								$this->add_ownership_change_comment($related_app, sprintf(lang("User '%s' was assigned"), $this->current_account_fullname()));
								// Also change status from NEW to PENDING for related applications
								if ($related_app['status'] == 'NEW')
								{
									$related_app['status'] = 'PENDING';
								}
								$this->bo->update($related_app);
							}
						}
					}
				}
			}

			return true;
		}

		return false;
	}

	protected function unassign_current_user(&$application)
	{
		$current_account_id = $this->current_account_id();

		if (!empty($current_account_id) && is_array($application) && array_key_exists('case_officer_id', $application) && $application['case_officer_id'] == $current_account_id)
		{
			$application['case_officer_id'] = null;
			$this->add_ownership_change_comment($application, sprintf(lang("User '%s' was unassigned"), $this->current_account_fullname()));

			// Handle related applications (for combined applications)
			if ($this->combine_applications)
			{
				$related_info = $this->bo->so->get_related_applications($application['id']);
				if (!empty($related_info['application_ids']))
				{
					foreach ($related_info['application_ids'] as $related_app_id)
					{
						if ($related_app_id != $application['id'])
						{
							$related_app = $this->bo->read_single($related_app_id);
							if ($related_app && array_key_exists('case_officer_id', $related_app) && $related_app['case_officer_id'] == $current_account_id)
							{
								$related_app['case_officer_id'] = null;
								$this->add_ownership_change_comment($related_app, sprintf(lang("User '%s' was unassigned"), $this->current_account_fullname()));
								$this->bo->update($related_app);
							}
						}
					}
				}
			}

			return true;
		}

		return false;
	}

	protected function assign_to_new_user(&$application, $account_id)
	{
		if (
			!empty($account_id) && is_array($application) &&
			!isset($application['case_officer_id']) || $application['case_officer_id'] != $account_id
		)
		{
			$application['case_officer_id'] = $account_id;
			$case_officer_full_name = $this->accounts_obj->get($application['case_officer_id'])->__toString();
			$this->add_ownership_change_comment($application, sprintf(lang("User '%s' was assigned"), $case_officer_full_name));

			// Handle related applications (for combined applications)
			if ($this->combine_applications)
			{
				$related_info = $this->bo->so->get_related_applications($application['id']);
				if (!empty($related_info['application_ids']))
				{
					foreach ($related_info['application_ids'] as $related_app_id)
					{
						if ($related_app_id != $application['id'])
						{
							$related_app = $this->bo->read_single($related_app_id);
							if ($related_app && (!isset($related_app['case_officer_id']) || $related_app['case_officer_id'] != $account_id))
							{
								$related_app['case_officer_id'] = $account_id;
								$this->add_ownership_change_comment($related_app, sprintf(lang("User '%s' was assigned"), $case_officer_full_name));
								// Also change status from NEW to PENDING for related applications
								if ($related_app['status'] == 'NEW')
								{
									$related_app['status'] = 'PENDING';
								}
								$this->bo->update($related_app);
							}
						}
					}
				}
			}

			return true;
		}

		return false;
	}

	protected function set_display_in_dashboard(&$application, $bool, $options = array())
	{
		if (!is_bool($bool) || $application['display_in_dashboard'] === $bool)
		{
			return false;
		}
		$options = array_merge(
			array('force' => false),
			$options
		);

		if (
			$options['force'] === false &&
			(!isset($application['case_officer_id']) || $application['case_officer_id'] != $this->current_account_id())
		)
		{
			return false;
		}

		$application['display_in_dashboard'] = ($bool === true ? 1 : 0);
		return true;
	}

	protected function is_assigned_to(&$application)
	{
		if (!empty($application['case_officer_id']))
		{
			$application['case_officer_full_name'] = $this->accounts_obj->get($application['case_officer_id'])->__toString();
		}
	}

	function add_comment_to_application($application_id, $comment, $changeStatus = null, $customer_name = null)
	{
		$application = $this->application_bo->read_single($application_id);

		$this->add_comment($application, $comment, 'comment', $customer_name);
		$this->set_display_in_dashboard($application, true, array('force' => true));
		$application['frontend_modified'] = 'now';

		if ($changeStatus && $application['status'] != $changeStatus)
		{
			$application['status'] = $changeStatus;
			$log_msg = "Status: " . strtolower(lang($application['status']));
			$this->add_comment($application, $log_msg, 'comment', $customer_name);
		}

		$this->bo->send_admin_notification($application, $comment);
		$this->bo->update($application);
	}


	protected function add_comment(&$application, $comment, $type = 'comment', $customer_name = null)
	{
		// Sanitise on write, same as the REST-layer producers (booking/services/ApplicationService.php,
		// bookingfrontend/services/applications/ApplicationCommentsService.php). Most callers here pass
		// system-generated text, but some (e.g. class.uiapplication.inc.php:4439) already pre-clean via
		// Sanitizer::get_var(..., 'html', ...) — idempotent on already-clean HTML — and at least one
		// (bookingfrontend/inc/class.uiallocation.inc.php equipment-change flow) concatenates raw
		// unsanitised $_POST content, which made this the one legacy write path still open.
		$application['comments'][] = array(
			'time' => 'now',
			'author' => $customer_name ? $customer_name : $this->current_account_fullname(),
			'comment' => Sanitizer::clean_html($comment),
			'type' => $type,
			// A legacy comment is about the whole application (ref #1392).
			'element_type' => null,
			'element_id' => null
		);
	}

	protected function add_ownership_change_comment(&$application, $comment)
	{
		$this->add_comment($application, $comment, self::COMMENT_TYPE_OWNERSHIP);
	}

	/**
	 * Filters application comments based on their types.
	 *
	 *
	 */
	protected function filter_application_comments(array &$application, array $types)
	{
		$types = array_fill_keys($types, true); //Convert to associative array with types as keys and values as true

		if (count($types) == 0 || !array_key_exists('comments', $application) || !is_array($application['comments']))
		{
			return;
		}

		$filtered_comments = array();
		foreach ($application['comments'] as &$comment)
		{
			isset($types[$comment['type']]) and $filtered_comments[] = $comment;
		}
		$application['comments'] = $filtered_comments;
	}

	function _get_user_list()
	{

		$user_list = $this->bo->so->get_user_list();
		array_unshift($user_list, array(
			'id'		 => -1 * $this->current_account_id(),
			'name'		 => lang('My assigned applications'),
			'selected'	 => 1
		));

		return $user_list;
	}

	private function _get_filters()
	{
		$filters = array();

		$filters[]	 = array(
			'type'	 => 'filter',
			'name'	 => 'status',
			'text'	 => lang('Status') . ':',
			'list'	 => array(
				array(
					'id'	 => '',
					'name'	 => lang('Not selected')
				),
				array(
					'id'		 => 'NEW',
					'name'		 => lang('NEW'),
					'selected'	 => 1
				),
				array(
					'id'	 => 'PENDING',
					'name'	 => lang('PENDING')
				),
				array(
					'id'	 => 'REJECTED',
					'name'	 => lang('REJECTED')
				),
				array(
					'id'	 => 'ACCEPTED',
					'name'	 => lang('ACCEPTED')
				),
				array(
					'id'	 => 'CANCELLED',
					'name'	 => lang('CANCELLED')
				)
			)
		);
		$filters[]	 = array(
			'type'				 => 'autocomplete',
			'name'				 => 'building',
			'ui'				 => 'building',
			'text'				 => lang('Building') . ':',
			'onItemSelect'		 => 'updateBuildingFilter',
			'onClearSelection'	 => 'clearBuildingFilter'
		);
		$filters[]	 = array(
			'type'	 => 'filter',
			'name'	 => 'activities',
			'text'	 => lang('Activity') . ':',
			'list'	 => $this->bo->so->get_activities_main_level(),
		);
		//			if (!isset($this->userSettings['apps']['admin']) && !$this->bo->has_role(booking_sopermission::ROLE_MANAGER))
		{
			$filters[] = array(
				'type'		 => 'filter',
				'multiple'	 => true,
				'name'		 => 'filter_case_officer_id',
				'text'		 => lang('case officer') . ':',
				'list'		 => $this->_get_user_list(),
			);
		}
		return $filters;
	}

	private function bulk_assign_text($key, $value = '')
	{
		$text = lang($key, $value);
		return strpos($text, '!') === 0 ? str_replace('%1', (string)$value, $key) : $text;
	}

	public function bulk_assign()
	{
		if (!$this->acl_edit)
		{
			phpgw::no_access();
		}

		self::set_active_menu('booking::applications::bulk_assign');
		$repo = new ApplicationRepository();
		$from = Sanitizer::get_var('from', 'int', 'REQUEST', 0);
		if (!is_int($from) || $from < 0)
		{
			phpgw::no_access();
		}
		$users = $repo->fetchBulkAssignmentTargets();
		$target_ids = array_column($users, 'id');

		if ($_SERVER['REQUEST_METHOD'] === 'POST')
		{
			$token = Sanitizer::get_var('token', 'string', 'POST', '');
			if (!is_string($token) || empty($_SESSION['booking_bulk_assign_token']) || !hash_equals($_SESSION['booking_bulk_assign_token'], $token))
			{
				phpgw::no_access();
			}

			$to = Sanitizer::get_var('to', 'int', 'POST', 0);
			$ids_json = Sanitizer::get_var('application_ids', 'string', 'POST', '');
			$ids = is_string($ids_json) ? json_decode($ids_json, true) : null;
			if (!$from || !is_int($to) || !$to || $from == $to || !in_array($to, $target_ids) || !is_array($ids) || !$ids
				|| array_filter($ids, static function ($id) { return !is_int($id) || $id <= 0; }))
			{
				Cache::message_set($this->bulk_assign_text('Please select applications and a different case officer'), 'error');
			}
			else
			{
				$ids = array_values(array_unique($ids));
				$target = $repo->fetchAccountName($to);
				try
				{
					if ($target === null)
					{
						throw new \RuntimeException('Target account no longer exists');
					}
					$repo->bulkReassignCaseOfficer($ids, $from, $to, $this->current_account_fullname(),
						Sanitizer::clean_html(sprintf(lang("User '%s' was assigned"), $target)));
					Cache::message_set($this->bulk_assign_text('%1 applications updated', count($ids)));
					self::redirect(array('menuaction' => 'booking.uiapplication.bulk_assign', 'from' => $from));
					return;
				}
				catch (\RuntimeException $e)
				{
					error_log('Bulk application reassignment failed: ' . $e->getMessage());
					Cache::message_set($this->bulk_assign_text('The applications could not be updated. Please reload and try again.'), 'error');
				}
			}
		}

		if (empty($_SESSION['booking_bulk_assign_token']))
		{
			$_SESSION['booking_bulk_assign_token'] = bin2hex(random_bytes(32));
		}
		$from_users = $this->bo->so->get_user_list();
		foreach ($from_users as &$user)
		{
			$user['selected'] = $user['id'] == $from ? 1 : 0;
		}
		unset($user);

		$applications = $from ? $repo->fetchApplicationsForCaseOfficer($from) : array();
		foreach ($applications as &$application)
		{
			$application['link'] = phpgw::link('/index.php', array('menuaction' => 'booking.uiapplication.show', 'id' => $application['id']));
			$application['status'] = lang($application['status']);
		}
		unset($application);

		Settings::getInstance()->update('flags', ['app_header' => lang('booking') . ' :: ' . $this->bulk_assign_text('bulk update assigned')]);
		phpgwapi_jquery::load_widget('select2');
		self::add_javascript('booking', 'base', 'application_bulk_assign.js');
		self::render_template_xsl('application_bulk_assign', array(
			'form_action' => self::link(array('menuaction' => 'booking.uiapplication.bulk_assign')),
			'filter_action' => phpgw::link('/index.php'),
			'from' => $from,
			'from_users' => array('user' => $from_users),
			'target_users' => array('user' => $users),
			'applications' => array('application' => $applications),
			'selection_help' => $this->bulk_assign_text('Only selected applications are updated; status is unchanged'),
			'token' => $_SESSION['booking_bulk_assign_token'],
		));
	}

	public function index()
	{
		if (Sanitizer::get_var('phpgw_return_as') == 'json')
		{
			return $this->query();
		}
		phpgwapi_jquery::load_widget('autocomplete');
		phpgwapi_jquery::load_widget('select2');
		$jqcal2 = createObject('phpgwapi.jqcal2');
		$jqcal2->add_listener('filter_from_');

		$data = array(
			'datatable_name' => $this->display_name,
			'form' => array(
				'toolbar' => array(
					'item' => array(
						array(
							'type' => 'date-picker',
							'id' => 'from_',
							'name' => 'from_',
							'value' => '',
							'text' => lang('from') . ':',
						),
					),
				),
			),
			'datatable' => array(
				'source' => self::link(array(
					'menuaction' => 'booking.uiapplication.index',
					'phpgw_return_as' => 'json'
				)),
				'sorted_by' => array('key' => 0, 'dir' => 'desc'), //id
				'field' => array(
					array(
						'key' => 'id',
						'label' => lang('ID'),
						'formatter' => 'JqueryPortico.formatLink'
					),
					array(
						'key' => 'from_',
						'label' => lang('From'),
						'sortable' => true
					),
					array(
						'key' => 'status',
						'label' => lang('Status')
					),
					array(
						'key' => 'type',
						'label' => lang('Type')
					),
					array(
						'key' => 'building_name',
						'label' => lang('Building')
					),
					array(
						'key' => 'resource_names',
						'label' => lang('resources'),
						'sortable' => false
					),
					array(
						'key' => 'created',
						'label' => lang('Created')
					),
					array(
						'key' => 'modified',
						'label' => lang('last modified')
					),
					array(
						'key' => 'name',
						'label' => lang('name')
					),
					array(
						'key' => 'activity_name',
						'label' => lang('Activity')
					),
					array(
						'key' => 'contact_name',
						'label' => lang('Contact')
					),
					array(
						'key' => 'case_officer_name',
						'label' => lang('case officer'),
						'sortable' => false
					),

					array(
						'key' => 'link',
						'hidden' => true
					)
				)
			),
		);

		$filters = $this->_get_filters();

		foreach ($filters as $filter)
		{
			$data['form']['toolbar']['item'][] = $filter;
		}

		$parameters			 = array(
			'parameter' => array(
				array(
					'name'	 => 'id',
					'source' => 'id'
				),
			)
		);

		$data['datatable']['actions'] = array();

		$data['datatable']['actions'][] = array(
			'my_name'		 => 'show',
			'statustext'	 => lang('show application'),
			'text'			 => lang('show'),
			'action'		 => phpgw::link('/index.php', array(
				'menuaction' => 'booking.uiapplication.show'
			)),
			'parameters'	 => json_encode($parameters)
		);

		$data['datatable']['actions'][] = array(
			'my_name'	 => 'view',
			'text'		 => lang('open view in new window'),
			'action'	 => phpgw::link('/index.php', array(
				'menuaction'	 => 'booking.uiapplication.show'
			)),
			'target'	 => '_blank',
			'parameters' => json_encode($parameters)
		);

		if ($this->acl_delete)
		{
			$data['datatable']['actions'][] = array(
				'my_name'		 => 'delete',
				'statustext'	 => lang('delete application'),
				'text'			 => lang('delete'),
				'confirm_msg'	 => lang('do you really want to delete this application'),
				'action'		 => phpgw::link('/index.php', array(
					'menuaction' => 'booking.uiapplication.delete'
				)),
				'parameters'	 => json_encode($parameters)
			);
		}

		if ($this->acl_edit)
		{
			$data['datatable']['actions'][] = array(
				'my_name'		 => 'archive_as rejected',
				'statustext'	 => lang('archive as rejected'),
				'text'			 => lang('archive as rejected'),
				'action'		 => phpgw::link('/index.php', array(
					'menuaction' => 'booking.uiapplication.archive_as_rejected',
					'delete'		 => 'dummy' // FIXME to trigger the json
				)),
				'parameters'	 => json_encode($parameters)
			);

			// archive as accepted
			$data['datatable']['actions'][] = array(
				'my_name'		 => 'archive_as accepted',
				'statustext'	 => lang('archive as accepted'),
				'text'			 => lang('archive as accepted'),
				'action'		 => phpgw::link('/index.php', array(
					'menuaction' => 'booking.uiapplication.archive_as_accepted',
					'delete'		 => 'dummy' // FIXME to trigger the json
				)),
				'parameters'	 => json_encode($parameters)
			);
		}


		$data['datatable']['new_item'] = self::link(array('menuaction' => 'booking.uiapplication.add'));

		self::render_template_xsl('datatable2', $data);
	}

	public function query()
	{
		$filters = array();
		$building_id = Sanitizer::get_var('filter_building_id', 'int', 'REQUEST', null);
		$case_officer_id = Sanitizer::get_var('filter_case_officer_id', 'int');

		$filter_id_sql = $this->bo->accessable_applications(!empty($case_officer_id) ? array_map('abs', $case_officer_id) : null, $building_id);

		if ($this->combine_applications)
		{
			$filters['where'][] = "(bb_application.id IN ({$filter_id_sql})) AND (bb_application.parent_id IS NULL OR bb_application.parent_id = bb_application.id)";
		}
		else
		{
			$filters['where'][] = "(bb_application.id IN ({$filter_id_sql}))";
		}

		$activity_id = Sanitizer::get_var('activities', 'int', 'REQUEST', null);
		if ($activity_id)
		{
			$filters['activity_id'] = $this->bo->so->get_activities($activity_id);
		}
		else
		{
			unset($filters['activity_id']);
		}
		$filters['status'] = 'NEW';

		$test = Sanitizer::get_var('status', 'string', 'REQUEST', null);
		if (!Sanitizer::get_var('status'))
		{
			$filters['status'] = array('NEW', 'PENDING', 'REJECTED', 'ACCEPTED', 'CANCELLED');
		}
		elseif (isset($test))
		{
			$filters['status'] = $test;
		}
		else
		{
			$filters['status'] = 'NEW';
		}

		$filter_from = Sanitizer::get_var('from_', 'string', 'REQUEST', null);

		if ($filter_from)
		{
			$filter_from2 = date('Y-m-d', phpgwapi_datetime::date_to_timestamp($filter_from));
			$filters['where'][] = "%%table%%" . sprintf(".from_ >= '%s 00:00:00'", Db::getInstance()->db_addslashes($filter_from2));
		}

		$search = Sanitizer::get_var('search');
		$order = Sanitizer::get_var('order');
		$columns = Sanitizer::get_var('columns');

		$params = array(
			'start' => Sanitizer::get_var('start', 'int', 'REQUEST', 0),
			'results' => Sanitizer::get_var('length', 'int', 'REQUEST', null),
			'query' => $search['value'],
			'sort' => $columns[$order[0]['column']]['data'],
			'dir' => $order[0]['dir'],
			'filters' => $filters
		);

		$applications = $this->bo->so->read($params);
		//                        var_dump($params);
		//                        exit();

		foreach ($applications['results'] as &$application)
		{
			if (strstr($application['building_name'], "%"))
			{
				$search = array(
					'%2C',
					'%C3%85',
					'%C3%A5',
					'%C3%98',
					'%C3%B8',
					'%C3%86',
					'%C3%A6'
				);
				$replace = array(',', 'Å', 'å', 'Ø', 'ø', 'Æ', 'æ');
				$application['building_name'] = str_replace($search, $replace, $application['building_name']);
			}

			if ($application['case_officer_id'])
			{
				$application['case_officer_name'] = $this->accounts_obj->get($application['case_officer_id'])->__toString();
			}

			// The Fra column shows bb_application.from_, which the writers keep at the
			// earliest date the application covers -- for a combined application that
			// spans the parent AND its active children.
			//
			// This used to take $application['dates'][0] instead. Two things were wrong
			// with that: the dates manytomany carries no 'order' (socommon only emits an
			// ORDER BY when one is declared), so element 0 was whichever row Postgres
			// happened to return first and not necessarily the earliest; and a parent's
			// own dates say nothing about a child that starts earlier.
			$application['from_'] = !empty($application['from_'])
				? pretty_timestamp($application['from_'])
				: '';

			// Add child application count only if combining applications
			if ($this->combine_applications)
			{
				$related_info = $this->bo->so->get_related_applications($application['id']);
				$total_count = $related_info['total_count'];
				$application['child_count'] = $total_count - 1; // For backward compatibility
				if ($total_count > 1)
				{
					$application['name'] = $application['name'] . ' (' . $total_count . ' ' . lang('applications') . ')';
				}
			}

			$application['status'] = lang($application['status']);
			$application['created'] = pretty_timestamp($application['created']);
			$application['modified'] = pretty_timestamp($application['modified']);
			$application['frontend_modified'] = pretty_timestamp($application['frontend_modified']);

			// Add type based on recurring_info
			$application['type'] = !empty($application['recurring_info']) ? lang('repeating') : lang('regular');
			$resources = $this->resource_bo->so->read(array('results' => 'all', 'filters' => array(
				'id' => $application['resources']
			)));

			$resource_names = array();

			if ($resources['results'])
			{
				foreach ($resources['results'] as $resource)
				{
					$resource_names[] = $resource['name'];
				}
			}
			$application['resource_names'] = implode(', ', $resource_names);
		}
		array_walk($applications["results"], array($this, "_add_links"), "booking.uiapplication.show");

		return $this->jquery_results($applications);
	}

	public function associated()
	{
		$application_id = Sanitizer::get_var('filter_application_id', 'int');
		$application = $this->bo->read_single($application_id);
		$case_officer = false;

		if ($this->is_assigned_to_current_user($application)) // || $this->acl->check('admin', Acl::ADD, 'booking'))
		{
			$case_officer = true;
		}

		// Get sort parameters from request
		$sort = Sanitizer::get_var('sort', 'string');
		$dir = Sanitizer::get_var('dir', 'string');

		// Get associations from all related applications for combined display only if combining is enabled
		if ($this->combine_applications)
		{
			$related_info = $this->bo->so->get_related_applications($application_id);
			$application_ids = $related_info['application_ids'];

			// Get associations from all related applications
			$all_associations = array();
			foreach ($application_ids as $app_id)
			{
				$app_associations = $this->assoc_bo->so->read(array(
					'filters' => array('application_id' => $app_id),
					'results' => 'all'
				));
				if (!empty($app_associations['results']))
				{
					$all_associations = array_merge($all_associations, $app_associations['results']);
				}
			}

			// Sort the combined associations if sort parameter is provided
			if ($sort && !empty($all_associations))
			{
				$sort_order = (strtolower($dir) === 'desc') ? SORT_DESC : SORT_ASC;

				// Extract the column to sort by
				$sort_column = array_column($all_associations, $sort);

				// Sort the associations
				array_multisort($sort_column, $sort_order, SORT_REGULAR, $all_associations);
			}

			$associations = array('results' => $all_associations);
		}
		else
		{
			// Single application - pass sort parameters to read method
			$associations = $this->assoc_bo->so->read(array(
				'filters' => array('application_id' => $application_id),
				'results' => 'all',
				'sort' => $sort,
				'dir' => $dir
			));
		}
		$sopurchase_order = createObject('booking.sopurchase_order');
		foreach ($associations['results'] as &$association)
		{
			if ($this->flags['currentapp'] == 'bookingfrontend')
			{
				unset($association['cost']);
			}
			else
			{
				$purchase_order = $sopurchase_order->get_purchase_order(0, $association['type'], $association['id']);
				if ($purchase_order)
				{
					$association['cost'] = 0;
					foreach ($purchase_order['lines'] as $line)
					{
						$association['cost'] += ($line['amount'] + $line['tax']);
					}
				}
			}
			$association['from_'] = pretty_timestamp($association['from_']);
			$association['to_'] = pretty_timestamp($association['to_']);
			$association['link'] = self::link(array(
				'menuaction' => 'booking.ui' . $association['type'] . '.edit',
				'id' => $association['id']
			));
			$association['dellink'] = $case_officer ? self::link(array(
				'menuaction' => 'booking.ui' . $association['type'] . '.delete',
				'id' => $association['id'],
				'application_id' => $association['application_id']
			)) : '';
			$association['type'] = lang($association['type']);
		}
		return $associations;
	}

	public function payments()
	{
		$application_id	 = Sanitizer::get_var('application_id', 'int');

		$params = array(
			'application_id' => $application_id,
			'sort' => Sanitizer::get_var('sort', 'string'),
			'dir' => Sanitizer::get_var('dir', 'string')
		);
		$payments		 = $this->bo->so->get_application_payments($params);

		$status_text = array(
			'completed'			 => lang('completed'),
			'new'				 => lang('new'),
			'pending'			 => lang('pending'),
			'voided'			 => lang('interrupted'),
			'refunded'			 => lang('refunded'),
			'partially_refunded' => lang('partially refunded'),
		);

		foreach ($payments['data'] as &$payment)
		{
			$payment['created_value'] = $this->phpgwapi_common->show_date($payment['created']);
			$payment['status_text'] = $status_text[$payment['status']];
			if ($this->flags['currentapp'] == 'booking')
			{
				switch ($payment['status'])
				{
					case 'completed':
						$payment['option_delete']	 = self::link(array(
							'menuaction'	 => 'booking.uiapplication.refund_payment',
							'id'			 => $payment['id'],
							'application_id' => $application_id
						));
						$payment['option_edit']		 = false;
						break;
					case 'pending':
					case 'new':
						$payment['option_edit']		 = self::link(array(
							'menuaction'	 => 'booking.uiapplication.cancel_payment',
							'id'			 => $payment['id'],
							'application_id' => $application_id
						));
						$payment['option_delete']	 = false;
						break;
					default:
						$payment['option_delete']	 = false;
						$payment['option_edit']		 = false;
						break;
				}
			}
		}
		return $payments;
	}

	function refund_payment()
	{
		$payment_id = Sanitizer::get_var('id', 'int');
		$application_id = Sanitizer::get_var('application_id', 'int');
		$application = $this->bo->read_single($application_id);

		if ($this->is_assigned_to_current_user($application))
		{
			$payment		 = $this->bo->so->get_payment($payment_id);
			$payment_method = strtolower($payment['payment_method']);
			$remote_order_id = $payment['remote_id'];
			$amount = $payment['amount'] * 100;
			$payment_helper = createObject("bookingfrontend.{$payment_method}_helper");
			$payment_helper->refund_payment($remote_order_id, $amount);
			$comment_text = "Refund: {$payment['amount']}";
			$this->add_comment($application, $comment_text);
			$this->bo->update($application);
		}
		else
		{
			Cache::message_set('current user is not assigned to application', 'error');
		}

		self::redirect(array('menuaction' => $this->url_prefix . '.show', 'id' => $application_id));
	}

	function cancel_payment()
	{
		$payment_id = Sanitizer::get_var('id', 'int');
		$application_id = Sanitizer::get_var('application_id', 'int');
		$application = $this->bo->read_single($application_id);
		if ($this->is_assigned_to_current_user($application))
		{
			$payment		 = $this->bo->so->get_payment($payment_id);
			$payment_method = $payment['payment_method'];
			if ($payment_method == 'Etterfakturering')
			{
				Cache::message_set('Kansellering av etterfakturering er ikke implementert', 'error');
			}
			else
			{
				$remote_order_id = $payment['remote_id'];
				$payment_helper = createObject("bookingfrontend.{$payment_method}_helper");
				$payment_helper->cancel_payment($remote_order_id);
			}
			$comment_text = "Cancel: {$payment['amount']}";
			$this->add_comment($application, $comment_text);
			$this->bo->update($application);
		}
		else
		{
			Cache::message_set('current user is not assigned to application', 'error');
		}
		self::redirect(array('menuaction' => $this->url_prefix . '.show', 'id' => $application_id));
	}

	function get_purchase_order()
	{
		$order_id = Sanitizer::get_var('id', 'int');
		//			$purchase_order = $this->bo->so->get_single_purchase_order($order_id);
		$purchase_order = createObject('booking.sopurchase_order')->get_single_purchase_order($order_id);

		if (!empty($purchase_order['lines']))
		{
			foreach ($purchase_order['lines'] as &$line)
			{
				$line['sum'] = number_format(($line['amount'] + $line['tax']), 2, '.', ' ');
				$line['amount'] = number_format($line['amount'], 2, '.', ' ');
				$line['tax'] = number_format($line['tax'], 2, '.', ' ');
				$line['unit_price'] = number_format($line['unit_price'], 2, '.', ' ');
			}
		}


		return $purchase_order;
	}

	public function articles()
	{
		$application_id = Sanitizer::get_var('application_id', 'int');

		// Get related applications (parent + children) for combined display only if combining is enabled
		$application_ids = array($application_id);
		if ($this->combine_applications)
		{
			$related_info = $this->bo->so->get_related_applications($application_id);
			$application_ids = $related_info['application_ids'];
		}

		$params = array(
			'application_ids' => $application_ids
		);

		return $this->bo->so->get_application_articles($params);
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

	protected function set_case_officer(&$application)
	{
		if (!empty($application['case_officer_id']))
		{
			$application['case_officer'] = array(
				'id' => $application['case_officer_id'],
				'name' => $application['case_officer_name'],
			);

			if ($application['case_officer_id'] == $this->current_account_id())
			{
				$application['case_officer']['is_current_user'] = true;
			}
		}
	}

	protected function extract_form_data($defaults = array())
	{
		$entity = array_merge($defaults, extract_values($_POST, $this->fields));
		$entity['agegroups'] = array();
		$this->agegroup_bo->extract_form_data($entity);
		$this->extract_customer_identifier($entity);

		// Handle recurring_info - convert empty string to null for JSON field
		if (isset($entity['recurring_info']) && $entity['recurring_info'] === '')
		{
			$entity['recurring_info'] = null;
		}

		return $entity;
	}

	protected function create_accepted_documents_comment_text($application)
	{
		if (count($application['accepted_documents']) < 1)
		{
			return null;
		}
		$comment_text = lang('The user has accepted the following documents') . ': ';
		foreach ($application['accepted_documents'] as $doc)
		{
			$doc_info = explode('::', $doc);
			$doc_type = $doc_info[0];
			$doc_id = $doc_info[1];
			switch ($doc_type)
			{
				default:
				case 'building':
					$document = $this->document_building->read_single($doc_id);
					break;
				case 'resource':
					$document = $this->document_resource->read_single($doc_id);
					break;
			}
			$comment_text .= $document['description'] . ' (' . $document['name'] . '), ';
		}
		$comment_text = substr($comment_text, 0, -2);

		return $comment_text;
	}

	public function cancel_block()
	{
		$resource_id = Sanitizer::get_var('resource_id', 'int', 'REQUEST');
		$building_id = Sanitizer::get_var('building_id', 'int', 'REQUEST');

		$from_ = date('Y-m-d H:i:s', phpgwapi_datetime::date_to_timestamp(Sanitizer::get_var('from_', 'string', 'GET')));
		$to_ = date('Y-m-d H:i:s', phpgwapi_datetime::date_to_timestamp(Sanitizer::get_var('to_', 'string', 'GET')));

		$bo_block = createObject('booking.boblock');

		$session_id = $this->sessions->get_session_id();

		if (!empty($session_id) && $resource_id)
		{
			$bo_block = createObject('booking.boblock');
			$bo_block->cancel_block($session_id, array(array('from_' =>  $from_, 'to_' =>  $to_)), array($resource_id));
		}

		self::redirect(array('menuaction' => 'bookingfrontend.uiresource.show', 'id' => $resource_id, 'building_id' => $building_id));
		//self::redirect(array());

	}
	public function set_block()
	{
		$resource_id = Sanitizer::get_var('resource_id', 'int', 'REQUEST', -1);
		$timezone	 = !empty($this->userSettings['preferences']['common']['timezone']) ? $this->userSettings['preferences']['common']['timezone'] : 'UTC';

		try
		{
			$DateTimeZone	 = new DateTimeZone($timezone);
		}
		catch (Exception $ex)
		{
			throw $ex;
		}

		$from_ = (new DateTime(Sanitizer::get_var('from_'), $DateTimeZone));
		$to_ = (new DateTime(Sanitizer::get_var('to_'), $DateTimeZone));
		$from_ = Sanitizer::get_var('from_');
		$to_ = Sanitizer::get_var('to_');

		//			$from_->setTimezone(new DateTimeZone('UTC'));
		//			$to_->setTimezone(new DateTimeZone('UTC'));

		$bo_block = createObject('booking.boblock');

		$session_id = $this->sessions->get_session_id();
		//			$collision = $this->bo->so->check_collision(array($resource_id), $from_->format('Y-m-d H:i:s'), $to_->format('Y-m-d H:i:s'), $session_id);
		$collision = $this->bo->so->check_collision(array($resource_id), $from_, $to_, $session_id);

		$status = '';
		$message = '';
		if ($collision)
		{
			$status = 'reserved';
			return array(
				'status' => $status,
				'message'	=> $message
			);
		}

		$previous_block = $bo_block->so->read(array(
			'filters' => array('where' =>  "(bb_block.active = 1"
				. " AND bb_block.session_id = '{$session_id}'"
				. " AND bb_block.resource_id = {$resource_id}"
				//					. " AND bb_block.from_ = '" . $from_->format('Y-m-d H:i:s') . "'"
				//					. " AND bb_block.to_ = '" . $to_->format('Y-m-d H:i:s') . "')"),
				. " AND bb_block.from_ = '{$from_}'"
				. " AND bb_block.to_ = '{$to_}')"),
			'results' => 1
		));


		if ($previous_block['total_records'] > 0)
		{
			$status = 'registered';
		}
		else
		{
			$block = array(
				'session_id'	=> $session_id,
				'resource_id'	=> $resource_id,
				//					'from_'			=> $from_->format('Y-m-d H:i:s'),
				//					'to_'			=> $to_->format('Y-m-d H:i:s')
				'from_'			=> $from_,
				'to_'			=> $to_
			);
			$receipt = $bo_block->add($block);
			if ($receipt['id'])
			{
				$status = 'saved';
				$message = $receipt['message'][0]['msg'];
			}
		}

		// --- WebSocket notification ---
		$notification = [
			'type' => 'block_set',
			'resource_id' => $resource_id,
			'from' => $from_,
			'to' => $to_,
			'user' => $this->userSettings['account_id'],
			'timestamp' => time()
		];
		// Send notification to WebSocket server (adjust URL/port as needed)

		try
		{
			$redis = new Predis\Client(['scheme' => 'tcp', 'host' => 'redis', 'port' => 6379]);
			$redis->publish('notifications', json_encode($notification));
		}
		catch (\Exception $e)
		{
			// Optionally log the error, but do not break the main application flow
			error_log('Redis publish failed: ' . $e->getMessage());
		}
		// --- End WebSocket notification ---


		// -- example of how to use the WebSocket server from the client side --
		// const ws = new WebSocket('ws://your-server:8081'); // Use your actual server/port
		//
		// ws.onopen = function() {
		//     console.log('WebSocket connection established');
		// };
		//
		// ws.onmessage = function(event) {
		//     const data = JSON.parse(event.data);
		//     // Handle the notification (e.g., show an alert or update the UI)
		//     alert('Notification: ' + data.type + ' for resource ' + data.resource_id);
		// };
		//
		// ws.onclose = function() {
		//     console.log('WebSocket connection closed');
		// };


		return array(
			'status' => $status,
			'message'	=> $message
		);
	}

	/**
	 * Check collision for resources with deny_application_if_booked = 1
	 * Returns JSON response for AJAX calls
	 */
	public function check_collision_for_deny_resources()
	{
		$resources = Sanitizer::get_var('resources', 'array', 'REQUEST', array());
		$from_ = Sanitizer::get_var('from_', 'string', 'REQUEST');
		$to_ = Sanitizer::get_var('to_', 'string', 'REQUEST');

		// Convert to proper format if needed
		if ($from_ && $to_)
		{
			$from_ = date('Y-m-d H:i:s', phpgwapi_datetime::date_to_timestamp($from_));
			$to_ = date('Y-m-d H:i:s', phpgwapi_datetime::date_to_timestamp($to_));
		}

		$session_id = $this->sessions->get_session_id();
		$has_collision = false;
		$resources_with_deny_flag = array();

		// Check each resource for deny_application_if_booked flag
		foreach ($resources as $resource_id)
		{
			$resource = $this->resource_bo->so->read_single((int)$resource_id);

			// Only check collision for resources with deny_application_if_booked = 1
			if ($resource && $resource['deny_application_if_booked'] == 1)
			{
				$resources_with_deny_flag[] = $resource_id;

				// Check for collision
				$collision = $this->bo->so->check_collision(array((int)$resource_id), $from_, $to_, $session_id);
				if ($collision)
				{
					$has_collision = true;
					break; // No need to check further if we found a collision
				}
			}
		}

		$response = array(
			'has_collision' => $has_collision,
			'resources_checked' => $resources_with_deny_flag,
			'message' => $has_collision ? lang('time_booking_conflicts') : ''
		);

		// Return JSON for AJAX calls
		if (Sanitizer::get_var('phpgw_return_as', 'string', 'REQUEST') == 'json')
		{
			header('Content-Type: application/json');
			echo json_encode($response);
			$this->phpgwapi_common->phpgw_exit();
		}

		return $response;
	}

	private function validate_limit_number($resource_id, $ssn, &$errors)
	{
		$resource = $this->resource_bo->so->read_single($resource_id);
		if ($resource['booking_limit_number_horizont'] > 0 && $resource['booking_limit_number'] > 0)
		{
			$limit_reached = $this->bo->so->check_booking_limit(
				$this->sessions->get_session_id(),
				$resource_id,
				$ssn,
				$resource['booking_limit_number_horizont'],
				$resource['booking_limit_number']
			);

			if ($limit_reached)
			{
				$errors['error_message'] = lang(
					'quantity limit (%1) exceeded for %2: maximum %3 times within a period of %4 days',
					$limit_reached,
					$resource['name'],
					$resource['booking_limit_number'],
					$resource['booking_limit_number_horizont']
				);
			}
		}
	}

	/**
	 * Enhanced parameter handling for resources and dates in booking_uiapplication
	 */

	private function parse_resources_parameter()
	{
		// Check for array format first
		$resources_array = Sanitizer::get_var('resources', 'array');
		if ($resources_array)
		{
			return array_map('intval', $resources_array);
		}

		// Check legacy comma-separated format
		$resources_string = Sanitizer::get_var('resource');
		if ($resources_string && $resources_string !== 'null')
		{
			return array_map('intval', explode(',', $resources_string));
		}

		// Check alternative legacy format
		$resources_alt = Sanitizer::get_var('resources', 'string');
		if ($resources_alt)
		{
			return array_map('intval', explode(',', $resources_alt));
		}

		// Check single resource_id
		$single_resource = Sanitizer::get_var('resource_id', 'int');
		if ($single_resource)
		{
			return array($single_resource);
		}

		return array();
	}

	private function parse_dates_parameter()
	{
		$timezone = !empty($this->userSettings['preferences']['common']['timezone']) ?
			$this->userSettings['preferences']['common']['timezone'] : 'UTC';

		try
		{
			$DateTimeZone = new DateTimeZone($timezone);
		}
		catch (Exception $ex)
		{
			throw $ex;
		}

		// Check for array format first - explicitly check if it's an array
		$dates_array = Sanitizer::get_var('dates', 'array', 'REQUEST', null);
		if (is_array($dates_array))
		{
			$combined_dates = array();
			foreach ($dates_array as $date_pair_str)
			{
				list($start_timestamp, $end_timestamp) = explode('_', $date_pair_str);
				$_start_time = new DateTime(date('Y-m-d H:i:s', (int)$start_timestamp));
				$_end_time = new DateTime(date('Y-m-d H:i:s', (int)$end_timestamp));
				$_start_time->setTimezone($DateTimeZone);
				$_end_time->setTimezone($DateTimeZone);

				$combined_dates[] = $this->_combine_dates(
					$_start_time->format('Y-m-d H:i:s'),
					$_end_time->format('Y-m-d H:i:s')
				);
			}
			return $combined_dates;
		}

		// Check legacy comma-separated format - explicitly request string type
		$dates_string = Sanitizer::get_var('dates', 'string', 'REQUEST', null);
		if (is_string($dates_string) && !empty($dates_string))
		{
			$dates_input = explode(',', $dates_string);
			$combined_dates = array();
			foreach ($dates_input as $date_pair_str)
			{
				list($start_timestamp, $end_timestamp) = explode('_', $date_pair_str);
				$_start_time = new DateTime(date('Y-m-d H:i:s', (int)$start_timestamp));
				$_end_time = new DateTime(date('Y-m-d H:i:s', (int)$end_timestamp));
				$_start_time->setTimezone($DateTimeZone);
				$_end_time->setTimezone($DateTimeZone);

				$combined_dates[] = $this->_combine_dates(
					$_start_time->format('Y-m-d H:i:s'),
					$_end_time->format('Y-m-d H:i:s')
				);
			}
			return $combined_dates;
		}

		// Check from_/to_ array format
		$from_dates = Sanitizer::get_var('from_', 'string', 'REQUEST', null);
		if (!is_null($from_dates))
		{
			return array_map(
				array($this, '_combine_dates'),
				Sanitizer::get_var('from_', 'string'),
				Sanitizer::get_var('to_', 'string')
			);
		}

		// Check start/end milliseconds format
		$start_time = Sanitizer::get_var('start', 'int', 'REQUEST', null);
		if (!is_null($start_time))
		{
			$_start_time = new DateTime(date('Y-m-d H:i:s', $start_time / 1000));
			$_end_time = new DateTime(date('Y-m-d H:i:s', Sanitizer::get_var('end', 'int') / 1000));
			$_start_time->setTimezone($DateTimeZone);
			$_end_time->setTimezone($DateTimeZone);

			return array_map(
				array($this, '_combine_dates'),
				(array)$_start_time->format('Y-m-d H:i:s'),
				(array)$_end_time->format('Y-m-d H:i:s')
			);
		}

		return array_map(array($this, '_combine_dates'), array(), array());
	}

	public function add()
	{
		$organization_number = Cache::session_get($this->module, self::ORGNR_SESSION_KEY);

		$building_id = Sanitizer::get_var('building_id', 'int', 'REQUEST', -1);
		$resource_id = Sanitizer::get_var('resource_id', 'int');
		$resource = $this->resource_bo->so->read_single($resource_id);
		$simple = Sanitizer::get_var('simple', 'bool');

		if ($this->flags['currentapp'] == 'bookingfrontend' && $resource['simple_booking_start_date'] && $resource['simple_booking_start_date'] < time() && !$simple)
		{
			self::redirect(array('menuaction' => 'bookingfrontend.uiresource.show', 'id' => $resource_id, 'building_id' => $building_id, 'simple' => true));
		}

		$bouser = new UserHelper();

		$errors = array();
		$user_data = Cache::session_get($bouser->get_module(), $bouser::USERARRAY_SESSION_KEY);
		if ($user_data['ssn'])
		{
			$this->validate_limit_number($resource_id, $user_data['ssn'], $errors);
		}

		$application_id = Sanitizer::get_var('application_id', 'int');
		if (isset($application_id))
		{
			$existing_application = $this->application_bo->read_single($application_id);
			$building_info = $this->bo->so->get_building_info($application_id);
			$building_id = $building_info['id'];

			if ($_SERVER['REQUEST_METHOD'] != 'POST')
			{
				$external_login_info = $bouser->validate_ssn_login(array('menuaction' => 'bookingfrontend.uiapplication.add'));

				if ($existing_application['customer_organization_number'] == $organization_number || $existing_application['customer_ssn'] == $external_login_info['ssn'])
				{
					$application['resources'] = $existing_application['resources'];
					$application['building_name'] = $existing_application['building_name'];
					$application['building_id'] = $building_id;
					$application['activity_id'] = $existing_application['activity_id'];
					$application['name'] = $existing_application['name'];
					$application['organizer'] = $existing_application['organizer'];
					$application['homepage'] = $existing_application['homepage'];
					$application['description'] = $existing_application['description'];
					$application['equipment'] = $existing_application['equipment'];
					$application['audience'] = $existing_application['audience'];
					$application['agegroups'] = $existing_application['agegroups'];
				}
				else
				{
					$errors['copy_permission'] = lang('Could not copy application');
				}
			}
		}

		if ($_SERVER['REQUEST_METHOD'] == 'POST')
		{
			$building = $this->building_bo->so->read(array('filters' => array('id' => $building_id)));

			array_set_default($_POST, 'resources', array());
			array_set_default($_POST, 'accepted_documents', array());
			array_set_default($_POST, 'from_', array());
			array_set_default($_POST, 'to_', array());

			$application = $this->extract_form_data();

			foreach ($_POST['from_'] as &$from)
			{
				$from = ($from) ? date("Y-m-d H:i:s", phpgwapi_datetime::date_to_timestamp($from)) : "";
			}
			foreach ($_POST['to_'] as &$to)
			{
				$to = ($to) ? date("Y-m-d H:i:s", phpgwapi_datetime::date_to_timestamp($to)) : "";
			}

			$application['dates'] = array_map(array($this, '_combine_dates'), $_POST['from_'], $_POST['to_']);
			$application['dates'] = array_map("unserialize", array_unique(array_map("serialize", $application['dates'])));
			$application['active'] = '1';
			$application['status'] = 'NEW';
			$application['created'] = 'now';
			$application['modified'] = 'now';
			$application['secret'] = $this->generate_secret();
			//				$application['secret_timestamp'] = time();
			$application['owner_id'] = $this->userSettings['account_id'];
			$application['building_name'] = $building['results'][0]['name'];
			$application['building_id'] = $building_id;

			// Handle a partial application
			$is_partial1 = false;
			$session_id_ok = true;
			if (isset($application['formstage']) && $application['formstage'] == 'partial1')
			{
				$is_partial1 = true;
				$application['status'] = 'NEWPARTIAL1';
				$session_id = $this->sessions->get_session_id();
				if (!empty($session_id))
				{
					$application['session_id'] = $session_id;
				}
				else
				{
					$session_id_ok = false;
				}
				// Application contains only event details. Use dummy values for contact fields
				$dummyfields_string = array('contact_name', 'contact_phone', 'responsible_city', 'responsible_street');
				foreach ($dummyfields_string as $field)
				{
					$application[$field] = 'dummy';
				}
				$application['contact_email'] = 'dummy@example.com';
				$application['contact_email2'] = 'dummy@example.com';
				$application['responsible_zip_code'] = '0000';
				$application['customer_identifier_type'] = 'organization_number';
				$application['customer_organization_number'] = '';
			}
			else if (isset($application['formstage']) && $application['formstage'] == 'partial2')
			{
				$is_partial1 = true;
				$application['status'] = 'NEWPARTIAL1';
				$session_id = $this->sessions->get_session_id();
				if (!empty($session_id))
				{
					$application['session_id'] = $session_id;
				}
				else
				{
					$session_id_ok = false;
				}
				// Application contains only event details. Use dummy values for contact fields
				$dummyfields_string = array(
					'contact_name',
					'contact_phone',
					'responsible_city',
					'responsible_street',
					'name',
					'organizer',
					'homepage',
					'description',
					'equipment'
				);
				foreach ($dummyfields_string as $field)
				{
					$application[$field] = 'dummy';
				}

				$application['contact_email'] = 'dummy@example.com';
				$application['contact_email2'] = 'dummy@example.com';
				$application['responsible_zip_code'] = '0000';
				$application['customer_identifier_type'] = 'organization_number';
				$application['customer_organization_number'] = '';
			}
			else if (isset($application['formstage']) && $application['formstage'] == 'legacy')
			{
				$application['name'] = $application['description'];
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

			/**
			 * In rare case of refresh or double-click
			 */
			if (phpgw::is_repost())
			{
				if ($is_partial1)
				{
					//						Cache::message_set(
					//							lang("Complete application text booking") .
					//							'<br/><button onclick="GoToApplicationPartialTwo()" class="btn btn-light mt-4" data-bind="visible: applicationCartItems().length > 0">' .
					//							lang("Complete applications") .
					//							'</button><button onclick="window.location.href = phpGWLink(\'bookingfrontend/\', {})" class="ml-2 btn btn-light mt-4" data-bind="visible: applicationCartItems().length > 0">' .
					//							lang("new application") .
					//							'</button>'
					//						);
					// Redirect to same URL so as to present a new, empty form
					self::redirect(array('menuaction' => $this->url_prefix . '.add_contact',  'id' => $resource_id, 'building_id' => $building_id));
				}
				else
				{
					$repost_add_application = 	Cache::session_get('booking', 'repost_add_application');
					$application = $this->bo->read_single($repost_add_application);
					self::redirect(array(
						'menuaction' => $this->url_prefix . '.show',
						'id' => $repost_add_application,
						'secret' => $application['secret']
					));
				}
			}

			$errors = $this->validate($application);
			if (!$session_id_ok)
			{
				$errors['session_id'] = lang('No session ID found, application aborted');
			}

			// if logged in
			$user_data = Cache::session_get($bouser->get_module(), $bouser::USERARRAY_SESSION_KEY);
			if ($user_data['ssn'])
			{
				$resources = $this->resource_bo->so->read(array(
					'sort'    => 'sort',
					'results' => 'all',
					'filters' => array('id' => $application['resources']),
					'results' => 'all'
				));

				foreach ($resources['results'] as $resource)
				{
					$this->validate_limit_number($resource['id'], $user_data['ssn'], $errors);
				}
				unset($resources);
				unset($resource);
			}
			if (!$is_partial1)
			{
				if ($_POST['contact_email'] != $_POST['contact_email2'])
				{
					$errors['email'] = lang('The e-mail addresses you entered do not match');
					$application['contact_email2'] = Sanitizer::get_var('contact_email2', 'string', 'POST');
				}
				else
				{
					$application['contact_email2'] = Sanitizer::get_var('contact_email2', 'string', 'POST');
				}
			}

			$audval_present = false;
			if (!empty($_POST['audience']))
			{
				foreach ($_POST['audience'] as $audval)
				{
					if (!empty($audval))
					{
						$audval_present = true;
						break;
					}
				}
			}

			if ($is_partial1 && !$audval_present)
			{
				$application['audience'] = array(1); // Dummy
			}
			else if (!$audval_present)
			{
				$errors['audience'] = lang("Select a target audience");
			}

			foreach ($application['agegroups'] as $ag)
			{
				if ($ag['male'] > 9999 || $ag['female'] > 9999)
				{
					$errors['agegroups'] = lang('Agegroups can not be larger than 9999 peoples');
				}
			}
			if ($building['results'][0]['deactivate_application'])
			{
				$errors['application_deactivated'] = lang('Application on this building is not possible.');
			}


			if (!$errors)
			{
				$comment_text = $this->create_accepted_documents_comment_text($application);
				if ($comment_text)
				{
					$this->add_comment($application, $comment_text);
				}

				$receipt = $this->bo->add($application);
				$application['id'] = $receipt['id'];

				if (!empty($purchase_order['lines']))
				{
					$purchase_order['application_id'] = $application['id'];
					createObject('booking.sopurchase_order')->add_purchase_order($purchase_order);
				}

				if (isset($_FILES['name']['name']) && $_FILES['name']['name'])
				{
					/** Start attachment * */
					$document_application = createObject('booking.uidocument_application');

					$document = array(
						'category' => 'other',
						'owner_id' => $application['id'],
						'files' => $this->get_files_from_post()
					);

					$document_errors = $document_application->bo->validate($document);

					if (!$document_errors)
					{
						try
						{
							booking_bocommon_authorized::disable_authorization();
							$document_receipt = $document_application->bo->add($document);
						}
						catch (booking_unauthorized_exception $e)
						{
							Cache::message_set(lang('Could not add object due to insufficient permissions'), 'error');
						}
					}
					else
					{
						$this->flash_form_errors($document_errors);
					}
				}
				/** End attachment * */
				$this->bo->so->update_id_string($application['id']);
				$this->bo->so->update_from_field($application['id']);
				if ($is_partial1)
				{
					// Redirect to same URL so as to present a new, empty form
					if ($simple)
					{
						self::redirect(array('menuaction' => $this->url_prefix . '.add_contact',  'id' => $resource_id, 'building_id' => $building_id));
					}
					else
					{
						//							Cache::message_set(
						//								lang("Complete application text booking") .
						//								'<br/><button onclick="GoToApplicationPartialTwo()" class="btn btn-light mt-4" data-bind="visible: applicationCartItems().length > 0">' .
						//								lang("Complete applications") .
						//								'</button><button onclick="window.location.href = phpGWLink(\'bookingfrontend/\', {})" class="ml-2 btn btn-light mt-4" data-bind="visible: applicationCartItems().length > 0">' .
						//								lang("new application") .
						//								'</button>'
						//							);
						self::redirect(array('menuaction' => $this->url_prefix . '.add_contact',  'id' => $resource_id, 'building_id' => $building_id));
					}
				}
				else
				{
					$this->bo->send_notification($application, true);
					Cache::message_set(lang("Your application has now been registered and a confirmation email has been sent to you.") . "<br />" .
						lang("A Case officer will review your application as soon as possible.") . "<br />" .
						lang(
							"Please check your Spam Filter if you are missing mail."
						));
					//						$this->flash(lang("Your application has now been registered and a confirmation email has been sent to you.")."<br />".
					//								 lang("A Case officer will review your application as soon as possible.")."<br />".
					//								 lang("Please check your Spam Filter if you are missing mail."));

					Cache::session_set('booking', 'repost_add_application', $receipt['id']);
					self::redirect(array(
						'menuaction' => $this->url_prefix . '.show',
						'id' => $receipt['id'],
						'secret' => $application['secret']
					));
				}
			}
			else
			{
				Cache::session_clear('phpgwapi', 'history');
			}
		}
		$application['resources'] = $this->parse_resources_parameter();
		if (!empty($application['resources']))
		{
			$first_resource = $this->resource_bo->read_single($application['resources'][0]);
			$activity_id = isset($first_resource['activity_id']) ? $first_resource['activity_id'] : null;
		}

		// NEW CODE: Replace existing dates handling with new method
		if (!isset($application['dates']))
		{
			$application['dates'] = $this->parse_dates_parameter();
		}
		array_set_default($application, 'building_id', $building_id);

		$_building = $this->building_bo->so->read_single($building_id);

		array_set_default($application, 'building_name', $_building['name']);
		array_set_default($application, 'audience', array());

		if ($application['building_name'] && strstr($application['building_name'], "%"))
		{
			$search = array('%C3%85', '%C3%A5', '%C3%98', '%C3%B8', '%C3%86', '%C3%A6');
			$replace = array('Å', 'å', 'Ø', 'ø', 'Æ', 'æ');
			$application['building_name'] = str_replace($search, $replace, $application['building_name']);
		}



		$this->flash_form_errors($errors);

		if (empty($application['resources']))
		{
			$application['resources_json'] = json_encode(array($resource_id));
		}
		else
		{
			$application['resources_json'] = json_encode(array_map('intval', $application['resources']));
		}
		$application['accepted_documents_json'] = json_encode($application['accepted_documents']);
		$application['dates_json'] = json_encode($application['dates']);
		$application['agegroups_json'] = json_encode($application['agegroups']);
		$top_level_activity = false;
		if (!$activity_id)
		{
			$activity_id = $_building['activity_id'];
			$top_level_activity = $activity_id;
		}
		if (!$activity_id)
		{
			$activity_id = Sanitizer::get_var('activity_id', 'int', 'REQUEST', -1);
		}
		if (!$top_level_activity)
		{
			$activity_path = $this->activity_bo->get_path($activity_id);
			$top_level_activity = $activity_path ? $activity_path[0]['id'] : -1;
		}
		$filter_activity_top = 0;
		if ($this->flags['currentapp'] == 'booking')
		{
			$application['cancel_link'] = self::link(array('menuaction' => 'booking.uiapplication.index'));
		}
		else if ($this->flags['currentapp'] == 'bookingfrontend')
		{
			$application['cancel_link'] = self::link(array(
				'menuaction' => 'bookingfrontend.uibuilding.schedule',
				'id' => $building_id
			));
			$filter_activity_top = $top_level_activity > 0 ? $top_level_activity : 0;
		}
		$application['frontpage_link'] = self::link(array());
		array_set_default($application, 'activity_id', $activity_id);
		$activities = $this->activity_bo->fetch_activities($filter_activity_top);
		$activities = $activities['results'];
		$agegroups = $this->agegroup_bo->fetch_age_groups($top_level_activity);
		$agegroups = $agegroups['results'];
		$audience = $this->audience_bo->fetch_target_audience($top_level_activity);
		//hack
		if ($application['audience'] == -1)
		{
			$application['audience'] = array();
		}
		$application['audience_json'] = json_encode(array_map('intval', $application['audience']));

		$audience = $audience['results'];

		$this->install_customer_identifier_ui($application);

		$application['customer_identifier_types']['ssn'] = 'SSN';
		if ($organization_number)
		{
			$application['customer_identifier_type'] = 'organization_number';
			$application['customer_organization_number'] = $organization_number;
			$orgid = $this->organization_bo->so->get_orgid($organization_number);
			$organization = $this->organization_bo->read_single($orgid);
			if ($organization['contacts'][0]['name'] != '')
			{
				$application['contact_name'] = $organization['contacts'][0]['name'];
				$application['contact_email'] = $organization['contacts'][0]['email'];
				$application['contact_phone'] = $organization['contacts'][0]['phone'];
			}
			else
			{
				$application['contact_name'] = $organization['contacts'][1]['name'];
				$application['contact_email'] = $organization['contacts'][1]['email'];
				$application['contact_phone'] = $organization['contacts'][1]['phone'];
			}
		}

		foreach ($application['dates'] as &$date)
		{
			$date['from_'] = pretty_timestamp($date['from_']);
			$date['to_'] = pretty_timestamp($date['to_']);
		}


		if (Sanitizer::get_var('phpgw_return_as', 'string', 'GET') == 'json')
		{
			echo json_encode(
				array(
					'application' => $application,
					'activities' => $activities,
					'agegroups' => $agegroups,
					'audience' => $audience
				)
			);

			$this->phpgwapi_common->phpgw_exit();
		}


		$jqcal2 = createObject('phpgwapi.jqcal2');
		if ($this->flags['currentapp'] != 'bookingfrontend')
		{
			$jqcal2->add_listener('start_date', 'datetime', !empty($default_dates) ? strtotime($default_dates[0]['from_']) : 0);
			$jqcal2->add_listener('end_date', 'datetime', !empty($default_dates) ? strtotime($default_dates[0]['to_']) : 0);
			self::adddatetimepicker();
			$tabs = array();
			$tabs['generic'] = array('label' => lang('Application Add'), 'link' => '#application_add');
			$active_tab = 'generic';
			$application['tabs'] = phpgwapi_jquery::tabview_generate($tabs, $active_tab);

			self::add_javascript('booking', 'base', 'application.js');
			phpgwapi_jquery::formvalidator_generate(array(
				'location',
				'date',
				'security',
				'file'
			), 'application_form');
		}

		// Get resources
		$resource_filters = array('active' => 1, 'rescategory_active' => 1, 'building_id' => $building_id);
		$_resources = $this->resource_bo->so->read(array('filters' => $resource_filters, 'sort' => 'sort', 'results' => -1));

		$resource_ids = array();
		$resources = array();
		$direct_booking = false;

		if (!empty($_resources['results']))
		{
			$_building_simple_booking = 0;
			foreach ($_resources['results'] as $_resource)
			{
				if (!empty($_resource['direct_booking']) && $_resource['direct_booking'] < time())
				{
					$_resource['name'] .= ' *';
					$direct_booking = true;
					$resource_ids[] = $_resource['id'];
				}

				if ($_resource['simple_booking'] == 1)
				{
					$_building_simple_booking++;
				}

				if ($simple && !$_resource['simple_booking'] == 1)
				{
					continue;
				}

				$resources[] = array(
					'id' => $_resource['id'],
					'name' => $_resource['name'],
					'selected' => $resource_id == $_resource['id'] ? 1 : 0
				);
			}

			if ($_building_simple_booking == count($_resources['results']))
			{
				$simple = true;
			}
		}

		if (!$simple)
		{
			$simple = Sanitizer::get_var('formstage') == 'partial2' ? true : false;
		}

		if ($this->flags['currentapp'] == 'bookingfrontend' && $simple)
		{
			$template = 'application_new_simple';

			/**
			 * possible initial value from calendar
			 * millisec
			 */
			$start = Sanitizer::get_var('start', 'int');

			if ($start)
			{
				$default_start_date = $start / 1000; //seconds
			}
			elseif (!empty($default_dates))
			{
				$default_start_date = $default_dates[0]['from_'];
			}
			else
			{
				$default_start_date = 0;
			}

			$_months_ahead = 2;
			$_date_ahead_ts = strtotime(date('Y-m-d') . " +{$_months_ahead} month");
			$_last_day_in_month = date('t', $_date_ahead_ts);
			$_year_ahead  = date('Y', $_date_ahead_ts);
			$_month_ahead  = date('n', $_date_ahead_ts);
			$_max_date_ts = mktime(0, 0, 0, $_month_ahead, $_last_day_in_month, $_year_ahead);

			//				_debug_array(date('Y-m-d', $_max_date_ts));

			$jqcal2->add_listener('start_date', 'date', $default_start_date, array(
				'min_date' => time(),
				'max_date' => $_max_date_ts,
			));
			self::add_javascript('bookingfrontend', 'base', 'application_new_simple.js', true);
		}
		else
		{
			$template = 'application_new';
		}

		$config = CreateObject('phpgwapi.config', 'booking')->read();
		if (!empty($config['activate_application_articles']))
		{
			if ($this->flags['currentapp'] == 'bookingfrontend')
			{
				self::add_javascript('bookingfrontend', 'base', 'purchase_order_add.js', true);
			}
			else
			{
				self::add_javascript('booking', 'base', 'purchase_order_edit.js');
			}
		}

		if ($this->userSettings['preferences']['common']['template_set'] == 'bookingfrontend_2')
		{
			self::add_javascript('bookingfrontend', 'bookingfrontend_2', 'components/light-box.js', true);
			phpgwapi_css::getInstance()->add_external_file("bookingfrontend/js/bookingfrontend_2/components/light-box.css");
		}

		if ($this->flags['currentapp'] == 'bookingfrontend' && !$simple)
		{
			phpgwapi_js::getInstance()->add_external_file("phpgwapi/templates/bookingfrontend/js/build/aui/aui-min.js");
			self::add_javascript('bookingfrontend', 'base', 'application_new.js', true);
		}

		self::add_javascript('phpgwapi', 'dateformatter', 'dateformatter.js');
		phpgwapi_js::getInstance()->validate_file('alertify', 'alertify.min', 'phpgwapi');
		phpgwapi_css::getInstance()->add_external_file('phpgwapi/js/alertify/css/alertify.min.css');
		phpgwapi_css::getInstance()->add_external_file('phpgwapi/js/alertify/css/themes/bootstrap.min.css');

		$_building['part_of_town'] = execMethod('property.solocation.get_part_of_town', $_building['location_code'])['part_of_town'];
		$_building['link'] = self::link(array('menuaction' => 'bookingfrontend.uibuilding.show', 'id' => $_building['id']));


		$articles = CreateObject('booking.soarticle_mapping')->get_articles($resource_ids);
		//            _debug_array(array(
		//                    'add_action'	 => self::link(array('menuaction' => $this->url_prefix . '.add', 'building_id' => $building_id, 'resource_id' => $resource_id, 'simple' => $simple)),
		//                    'application'	 => $application,
		//                    'activities'	 => $activities,
		//                    'agegroups'		 => $agegroups,
		//                    'audience'		 => $audience,
		//                    'building'	     => $_building,
		//                    'resource_list'	 => array('options' => $resources),
		//                    'direct_booking' => $direct_booking,
		//                    'config'		 => $config,
		//                    'has_articles'	 => !!$articles,
		//                    'tax_code_list'	 => json_encode(execMethod('booking.bogeneric.read', array('location_info' => array('type' => 'tax', 'order' => 'id')))),
		//                )
		//            );die();
		self::add_external_css_with_search($template . '.css', false);
		self::render_template_xsl(
			$template,
			array(
				'add_action'	 => self::link(array('menuaction' => $this->url_prefix . '.add', 'building_id' => $building_id, 'resource_id' => $resource_id, 'simple' => $simple)),
				'application'	 => $application,
				'activities'	 => $activities,
				'agegroups'		 => $agegroups,
				'audience'		 => $audience,
				'building'	     => $_building,
				'resource_list'	 => array('options' => $resources),
				'direct_booking' => $direct_booking,
				'config'		 => $config,
				'has_articles'	 => !!$articles,
				'tax_code_list'	 => json_encode(execMethod('booking.bogeneric.read', array('location_info' => array('type' => 'tax', 'order' => 'id')))),
			)
		);
	}

	public function check_booking_limit($session_id, $ssn, $resources)
	{
		$_limit_reached = 0;
		foreach ($resources['results'] as $resource)
		{
			if ($resource['booking_limit_number_horizont'] > 0 && $resource['booking_limit_number'] > 0)
			{
				$limit_reached = $this->bo->so->check_booking_limit(
					$session_id,
					$resource['id'],
					$ssn,
					$resource['booking_limit_number_horizont'],
					$resource['booking_limit_number']
				);

				if ($limit_reached)
				{
					$_limit_reached += $limit_reached;
					$error_message = lang(
						'quantity limit (%1) exceeded for %2: maximum %3 times within a period of %4 days',
						$limit_reached,
						$resource['name'],
						$resource['booking_limit_number'],
						$resource['booking_limit_number_horizont']
					);

					Cache::message_set($error_message, 'error');
				}
			}
		}
		return $_limit_reached;
	}

	function update_contact_informtation(&$partial2 = array())
	{
		/**
		 * check external login - and return here
		 */
		$bouser = new UserHelper();

		$external_login_info = $bouser->validate_ssn_login(array(), true);

		if (!$organization_number = Sanitizer::get_var('session_org_id', 'string', 'GET'))
		{
			$organization_number = Cache::session_get($this->module, self::ORGNR_SESSION_KEY);
		}

		$errors = array();

		if ($_SERVER['REQUEST_METHOD'] == 'POST')
		{
			$partial2 = $this->extract_form_data();

			$customer_organization_number_fallback		 = Sanitizer::get_var('customer_organization_number_fallback');
			$customer_organization_number_arr			 = explode('_', Sanitizer::get_var('customer_organization_number'));
			if (!empty($customer_organization_number_arr[0]))
			{
				$partial2['customer_organization_id']		 = $customer_organization_number_arr[0];
				$partial2['customer_organization_number']	 = $customer_organization_number_arr[1];
				$organization								 = $this->organization_bo->read_single(intval($customer_organization_number_arr[0]));
				$partial2['customer_organization_name']		 = $organization['name'];

				if (!empty($organization['city']))
				{
					$partial2['responsible_city']		 = $organization['city'];
				}
				if (!empty($organization['street']))
				{
					$partial2['responsible_street']		 = $organization['street'];
				}
				if (!empty($organization['zip_code']))
				{
					$partial2['responsible_zip_code']		 = $organization['zip_code'];
				}

				$update_org = false;
				if (!$organization['customer_identifier_type'] == 'organization_number')
				{
					$organization['customer_identifier_type'] = 'organization_number';
					$update_org = true;
				}

				if (!empty($customer_organization_number_arr[1]) && empty($organization['customer_organization_number']))
				{
					$organization['customer_organization_number'] = $customer_organization_number_arr[1];
					$update_org = true;
				}

				if ($update_org && !$this->organization_bo->validate($organization) && $organization_number == $customer_organization_number_arr[1])
				{
					$this->organization_bo->update($organization);
				}
			}
			else if ($customer_organization_number_fallback)
			{
				$partial2['customer_organization_number']	 = str_replace(" ", "", $customer_organization_number_fallback);
				$partial2['customer_identifier_type']	 = 'organization_number';
				$organization_info = $this->organization_bo->get_organization_info($partial2['customer_organization_number']);
				if (!empty($organization_info['id']))
				{
					$partial2['customer_organization_id']		 = $organization_info['id'];
				}
				else
				{
					$organization_info = $this->add_organization($partial2, $external_login_info['ssn']);
					if (!empty($organization_info['id']))
					{
						$partial2['customer_organization_id']		 = $organization_info['id'];
						$partial2['customer_organization_name']		 = $organization_info['name'];

						/**
						 * Do something clever later on, as redirect to organization details - or something
						 */
						$organization_created = true;
					}
				}

				if (!empty($organization_info['city']))
				{
					$partial2['responsible_city']		 = $organization_info['city'];
				}
				if (!empty($organization_info['street']))
				{
					$partial2['responsible_street']		 = $organization_info['street'];
				}
				if (!empty($organization_info['zip_code']))
				{
					$partial2['responsible_zip_code']		 = $organization_info['zip_code'];
				}
			}

			// Application contains only contact details. Use dummy values for event fields
			$dummyfields_string = array('building_name', 'name', 'organizer', 'secret', 'status');
			foreach ($dummyfields_string as $field)
			{
				$partial2[$field] = 'dummy';
			}
			$dummyfields_int = array('activity_id', 'owner_id', 'building_id');
			foreach ($dummyfields_int as $field)
			{
				$partial2[$field] = 1;
			}
			$partial2['agegroups'] = array(array('agegroup_id' => 1, 'male' => 1, 'female' => 1));
			$partial2['audience']  = array(1);
			//dummy-dates in the future, to pass the temporary validation
			$partial2['dates']     = array(array('from_' => '2099-01-01 00:00:00', 'to_' => '2099-01-01 01:00:00'));
			$partial2['resources'] = array(-1);

			$errors = array_merge($this->errors, $this->validate($partial2));

			$session_id = $this->sessions->get_session_id();
			if (empty($session_id))
			{
				$errors['session_id'] = lang('No session ID found, application aborted');
			}

			if ($_POST['contact_email'] != $_POST['contact_email2'])
			{
				$errors['email'] = lang('The e-mail addresses you entered do not match');
			}
			$partial2['contact_email2'] = Sanitizer::get_var('contact_email2', 'string', 'POST');

			if (!$errors)
			{
				// Get data on prior partial applications for this session ID
				$partials = $this->bo->get_partials_list($session_id);
				if ($partials['total_records'] == 0)
				{
					$errors['records'] = lang("No partial applications exist for this session, contact details are not saved");
					// Redirect to the front page
					self::redirect(array());
				}
				else
				{
					$partial2_fields = array(
						'contact_email',
						'contact_name',
						'contact_phone',
						'customer_identifier_type',
						'customer_organization_number',
						'customer_organization_id',
						'customer_organization_name',
						'customer_ssn',
						'responsible_city',
						'responsible_street',
						'responsible_zip_code'
					);
					foreach ($partials['results'] as &$application)
					{
						// Remove certain unused fields from the update
						unset($application['frontend_modified']);
						// Add the contact data from partial2
						foreach ($partial2_fields as $field)
						{
							$application[$field] = $partial2[$field];
						}
						// Update status fields
						$application['created'] = 'now';
						$application['modified'] = 'now';

						if (empty($application['customer_ssn']))
						{
							$application['customer_ssn'] = Sanitizer::get_var('customer_ssn', 'string', 'POST');
						}

						$receipt = $this->bo->update($application);

						$this->update_user_info($application, $external_login_info);


						/**
						 * Handle limit
						 */
						$resources = $this->resource_bo->so->read(array(
							'sort'    => 'sort',
							'results' => 'all',
							'filters' => array('id' => $application['resources']),
							'results' => 'all'
						));

						$direct_booking = false;
						$check_direct_booking = 0;

						$from_dates = array();
						foreach ($application['dates'] as $date)
						{
							$from_dates[] = strtotime($date['from_']);
						}
						unset($date);

						foreach ($resources['results'] as $resource)
						{
							$max_date = max($from_dates);

							if ($resource['direct_booking'] && $resource['direct_booking'] < $max_date)
							{
								$check_direct_booking++;
							}
						}
						if ($resources['results'] && count($resources['results']) == $check_direct_booking)
						{
							$collision_dates = array();
							foreach ($application['dates'] as &$date)
							{
								$collision = $this->bo->so->check_collision($application['resources'], $date['from_'], $date['to_'], $session_id);
								if ($collision)
								{
									$collision_dates[] = $date['from_'];
								}
							}

							if (!$collision_dates)
							{
								$direct_booking = true;
							}
						}


						$limit_reached = $this->check_booking_limit($session_id, $external_login_info['ssn'], $resources);

						if ($limit_reached)
						{
							$errors['error_message'] = lang(
								'quantity limit (%1) exceeded for %2: maximum %3 times within a period of %4 days',
								$limit_reached,
								$resource['name'],
								$resource['booking_limit_number'],
								$resource['booking_limit_number_horizont']
							);


							Db::getInstance()->transaction_begin();
							CreateObject('booking.souser')->collect_users($application['customer_ssn']);
							$bo_block = createObject('booking.boblock');
							$bo_block->cancel_block($session_id, $application['dates'], $application['resources']);

							createObject('booking.sopurchase_order')->delete_purchase_order($application['id']);
							$this->bo->delete_application($application['id']);
							Db::getInstance()->transaction_commit();
							if (!Sanitizer::get_var('phpgw_return_as', 'string', 'GET') == 'json')
							{
								Cache::message_set(implode("<br/>", array_values($errors)));
								self::redirect(array());
							}
						}
					}
				}
			}
		}

		/**
		 * hack
		 */
		if (isset($errors['from_']) && is_array($errors['from_']))
		{
			$errors['from_'] = implode(', ', $errors['from_']);
		}
		if (isset($errors['customer_organization_number']) && is_array($errors['customer_organization_number']))
		{
			$errors['customer_organization_number'] = implode(', ', $errors['customer_organization_number']);
		}

		if (empty($partial2['responsible_street']) && !empty($external_login_info['street']))
		{
			$partial2['responsible_street'] = $external_login_info['street'];
		}
		if (empty($partial2['responsible_zip_code']) && !empty($external_login_info['zip_code']))
		{
			$partial2['responsible_zip_code'] = $external_login_info['zip_code'];
		}
		if (empty($partial2['responsible_city']) && !empty($external_login_info['city']))
		{
			$partial2['responsible_city'] = $external_login_info['city'];
		}

		$contact_info = array(
			'responsible_street' => $partial2['responsible_street'],
			'responsible_zip_code' => $partial2['responsible_zip_code'],
			'responsible_city' => $partial2['responsible_city']
		);
		return array(
			'status'		 => $errors ? 'error' : 'saved',
			'direct_booking' => $direct_booking,
			'message'		 => preg_replace('/\<br(\s*)?\/?\>/i', PHP_EOL, implode(', ', array_values($errors))),
			'contact_info'	 => $contact_info
		);
	}

	function add_contact()
	{

		/**
		 * When returning from vipps
		 */
		$payment_order_id = Sanitizer::get_var('payment_order_id', 'string', 'GET');

		/**
		 * check external login - and return here
		 */
		$bouser = new UserHelper();

		$external_login_info = $bouser->validate_ssn_login(array(
			'menuaction' => 'bookingfrontend.uiapplication.add_contact'
		));

		if (!$organization_number = Sanitizer::get_var('session_org_id', 'string', 'GET'))
		{
			$organization_number = Cache::session_get($this->module, self::ORGNR_SESSION_KEY);
		}

		$errors = array();

		$partial2 = array();
		$partial2['frontpage_url'] = self::link(array('menuaction' => 'bookingfrontend.uisearch.index'));

		//inspect resources for prepayment
		$session_id	 = $this->sessions->get_session_id();
		$partials	 = $this->bo->get_partials_list($session_id);
		foreach ($partials['results'] as $application)
		{
			$resources = $this->resource_bo->so->read(array(
				'sort'		 => 'sort',
				'results'	 => 'all',
				'filters'	 => array('id' => $application['resources']),
				'results'	 => 'all'
			));

			$activate_prepayment = 0;
			foreach ($resources['results'] as $resource)
			{
				if ($resource['activate_prepayment'])
				{
					$activate_prepayment++;
				}
			}
		}

		if ($_SERVER['REQUEST_METHOD'] == 'POST')
		{
			$this->update_contact_informtation($partial2);

			// Get data on prior partial applications for this session ID
			if ($partials['total_records'] == 0)
			{
				$errors['records'] = lang("No partial applications exist for this session, contact details are not saved");
				// Redirect to the front page
				self::redirect(array());
			}
			else
			{
				foreach ($partials['results'] as &$application)
				{
					// Remove certain unused fields from the update
					unset($application['frontend_modified']);
					// Add the contact data from partial2
					// Update status fields


					Db::getInstance()->transaction_begin();

					//						$application['status'] = 'NEW';
					//						$application['created'] = 'now';
					//						$application['modified'] = 'now';
					//						$application['session_id'] = null;
					//						$receipt = $this->bo->update($application);

					/**
					 * Start direct booking
					 */

					$resources = $this->resource_bo->so->read(array(
						'sort'    => 'sort',
						'results' => 'all',
						'filters' => array('id' => $application['resources']),
						'results' => 'all'
					));

					$direct_booking = false;
					$check_direct_booking = 0;
					$collision_dates = array();

					$from_dates = array();
					foreach ($application['dates'] as $date)
					{
						$from_dates[] = strtotime($date['from_']);
					}
					unset($date);

					foreach ($resources['results'] as $resource)
					{
						$max_date = max($from_dates);

						if ($resource['direct_booking'] && $resource['direct_booking'] < $max_date)
						{
							$check_direct_booking++;
						}
					}
					if ($resources['results'] && count($resources['results']) == $check_direct_booking)
					{
						Db::getInstance()->query('LOCK TABLE bb_block, bb_allocation, bb_allocation_resource, bb_event, bb_event_resource, bb_event_date, bb_application IN EXCLUSIVE MODE', __LINE__, __FILE__);

						foreach ($application['dates'] as &$date)
						{
							$collision = $this->bo->so->check_collision($application['resources'], $date['from_'], $date['to_'], $session_id);
							if ($collision)
							{
								$collision_dates[] = $date['from_'];
							}
						}

						if (!$collision_dates)
						{
							$direct_booking = true;
						}
					}

					/**
					 * End Direct booking, check for collision
					 */
					if ($collision_dates && $direct_booking)
					{
						Cache::message_set('Det er desverre opptatt', 'error');
						Db::getInstance()->transaction_abort();
						$this->delete_partial($application['id']);
						self::redirect(array());
					}
					else if ($direct_booking)
					{
						$application['status'] = 'ACCEPTED';
						$receipt = $this->bo->update($application);

						$event = $application;
						unset($event['id']);
						unset($event['id_string']);
						$event['application_id'] = $application['id'];
						$event['completed'] = '0';
						$event['is_public'] = 0;
						$event['include_in_list'] = 0;
						$event['reminder'] = 0;
						$event['customer_internal'] = 0;
						$this->get_event_cost($event);

						$building_info = $this->bo->so->get_building_info($application['id']);
						$event['building_id'] = $building_info['id'];
						$booking_boevent = createObject('booking.boevent');
						$errors = array();

						/**
						 * Validate timeslots
						 */
						foreach ($application['dates'] as $checkdate)
						{
							$event['from_'] = $checkdate['from_'];
							$event['to_'] = $checkdate['to_'];
							$errors = array_merge($errors, $booking_boevent->validate($event));
						}
						unset($checkdate);

						if (!$errors)
						{
							CreateObject('booking.souser')->collect_users($application['customer_ssn']);
							$bo_block = createObject('booking.boblock');
							$bo_block->cancel_block($session_id, $application['dates'], $application['resources']);

							/**
							 * Add event for each timeslot
							 */
							foreach ($application['dates'] as $checkdate)
							{
								$event['from_'] = $checkdate['from_'];
								$event['to_'] = $checkdate['to_'];
								$receipt = $booking_boevent->so->add($event);
								$booking_boevent->so->update_id_string($receipt['id']);
							}

							createObject('booking.sopurchase_order')->identify_purchase_order($application['id'], $receipt['id'], 'event');

							$this->add_payment(array($application['id']));

							Db::getInstance()->transaction_commit();
							$this->bo->send_notification($application);
						}
						else
						{
							Db::getInstance()->transaction_abort();
							foreach ($errors as $key => $error_values)
							{
								Cache::message_set($error_values, 'error');
							}
						}
					}
					else if ($check_direct_booking)
					{
						Db::getInstance()->transaction_abort();
						Cache::message_set('Det er desverre opptatt', 'error');
						$this->delete_partial($application['id']);
						self::redirect(array());
					}
					else
					{
						$application['status'] = 'NEW';
						$application['created'] = 'now';
						$application['modified'] = 'now';
						$application['session_id'] = null;
						$receipt = $this->bo->update($application);

						CreateObject('booking.souser')->collect_users($application['customer_ssn']);
						Db::getInstance()->transaction_commit();
						$this->bo->send_notification($application, true);
					}
				}

				if (!$errors)
				{
					if ($direct_booking)
					{
						$messages = array(
							'one' => array(
								'registered' => "Your application has now been processed and a confirmation email has been sent to you.",
								'review' => ""
							),
							'multiple' => array(
								'registered' => "Your applications have now been processed and confirmation emails have been sent to you.",
								'review' => ""
							)
						);
					}
					else
					{
						$messages = array(
							'one' => array(
								'registered' => "Your application has now been registered and a confirmation email has been sent to you.",
								'review' => "A Case officer will review your application as soon as possible."
							),
							'multiple' => array(
								'registered' => "Your applications have now been registered and confirmation emails have been sent to you.",
								'review' => "A Case officer will review your applications as soon as possible."
							)
						);
					}

					$msgset = $partials['total_records'] > 1 ? 'multiple' : 'one';

					$message_arr = array();

					$message_arr[] = lang($messages[$msgset]['registered']);
					if ($messages[$msgset]['review'])
					{
						$message_arr[] = lang($messages[$msgset]['review']);
					}
					$message_arr[] = lang("Please check your Spam Filter if you are missing mail.");

					Cache::message_set(implode("<br/>", $message_arr));
				}
				// Redirect to the front page
				self::redirect(array());
			}
		}

		if (!empty($external_login_info['ssn']))
		{
			$user_id = CreateObject('booking.souser')->get_user_id($external_login_info['ssn']);
			if ($user_id)
			{
				$user = CreateObject('booking.bouser')->read_single($user_id);
				$external_login_info['phone'] = $user['phone'] ? $user['phone'] : $external_login_info['phone'];
				$external_login_info['email'] = $user['email'] ? $user['email'] : $external_login_info['email'];
				$external_login_info['name'] = $user['name'] ? $user['name'] : $external_login_info['name'];
				$external_login_info['street'] = $user['street'] ? $user['street'] : $external_login_info['street'];
				$external_login_info['zip_code'] = $user['zip_code'] ? $user['zip_code'] : $external_login_info['zip_code'];
				$external_login_info['city'] = $user['city'] ? $user['city'] : $external_login_info['city'];
			}

			$partial2['customer_ssn'] = $external_login_info['ssn'];
		}
		if (empty($partial2['contact_email']) && !empty($external_login_info['email']))
		{
			$partial2['contact_email'] = $external_login_info['email'];
			$partial2['contact_email2'] = $external_login_info['email'];
		}
		if (empty($partial2['contact_phone']) && !empty($external_login_info['phone']))
		{
			$partial2['contact_phone'] = $external_login_info['phone'];
		}


		if (empty($partial2['contact_name']) && !empty($external_login_info['name']))
		{
			$partial2['contact_name'] = $external_login_info['name'];
		}
		if (empty($partial2['responsible_street']) && !empty($external_login_info['street']))
		{
			$partial2['responsible_street'] = $external_login_info['street'];
		}
		if (empty($partial2['responsible_zip_code']) && !empty($external_login_info['zip_code']))
		{
			$partial2['responsible_zip_code'] = $external_login_info['zip_code'];
		}
		if (empty($partial2['responsible_city']) && !empty($external_login_info['city']))
		{
			$partial2['responsible_city'] = $external_login_info['city'];
		}

		$this->flash_form_errors($errors);
		$partial2['cancel_link'] = self::link(array());
		self::add_javascript('bookingfrontend', 'base', 'application.js');


		if (!$bouser->is_logged_in())
		{
			$bouser->log_in();
		}

		$orgs = (array)Cache::session_get($bouser->get_module(), $bouser::ORGARRAY_SESSION_KEY);

		$orgnumbers = array();
		foreach ($orgs as $org)
		{
			$orgnumbers[] = $org['orgnumber'];
		}

		$session_org_id = Sanitizer::get_var('session_org_id');

		if ($session_org_id && in_array($session_org_id, $orgnumbers))
		{
			$organization_number = $session_org_id;
		}
		else
		{
			$organization_number = $bouser->orgnr;
		}

		$delegate_data = CreateObject('booking.souser')->get_delegate($external_login_info['ssn'], $organization_number);

		$filtered_delegate_data = array();
		foreach ($delegate_data as $delegate_entry)
		{
			if ($delegate_entry['active'])
			{
				$filtered_delegate_data[] = $delegate_entry;
			}
		}

		/**
		 * This one is for bookingfrontend
		 */
		self::add_javascript('bookingfrontend', 'base', 'application_contact.js', true);
		phpgwapi_jquery::load_widget('select2');


		$location_id		 = $this->locations->get_id('booking', 'run');
		$custom_config		 = CreateObject('admin.soconfig', $location_id)->read();

		$payment_methods = array();
		if ($activate_prepayment && !empty($custom_config['payment']['method']) && !empty($custom_config['Vipps']['active']))
		{
			$vipps_logo = 'continue_with_vipps_rect_210';

			switch ($this->userSettings['preferences']['common']['lang'])
			{
				case 'no':
				case 'nn':
					$vipps_logo .= "_NO";
					break;

				default:
					$vipps_logo .= "_EN";
					break;
			}
			$payment_methods[] = array(
				'method'	 => 'vipps',
				'logo'		 => $this->phpgwapi_common->image('bookingfrontend', $vipps_logo)
			);
		}

		/**
		 * Check on return from external payment operator
		 */
		$selected_payment_method =  Cache::session_get('bookingfrontend', 'payment_method');

		self::render_template_xsl(
			'application_contact',
			array(
				'application'			 => $partial2,
				'delegate_data'			 => $filtered_delegate_data,
				'payment_methods'		 => $payment_methods,
				'selected_payment_method' => $selected_payment_method,
				'add_img'				 => $this->phpgwapi_common->image('phpgwapi', 'add2'),
				'config'				 => CreateObject('phpgwapi.config', 'booking')->read(),
				'payment_order_id'		 => $payment_order_id
			)
		);
	}

	private function add_organization($partial2, $ssn)
	{
		try
		{
			$organization_number = \App\Validation\FieldRule::orgNumber()->clean($partial2['customer_organization_number']);
		}
		catch (\App\Validation\ValidationFailedException $e)
		{
			return false;
		}

		if ($organization_number == '000000000')
		{
			return false;
		}

		$organization_info = createObject('bookingfrontend.organization_helper')->get_organization($organization_number);

		if (!$organization_info)
		{
			$this->errors['organization_number'] = "Kunne ikke finne nummeret '{$organization_number}' i Brønnøysundregistrene";
		}

		$activities = CreateObject('booking.soactivity')->read(array('filters' => array('active' => 1)));

		// just guessing...
		$first_activity = $activities['results'][0]['id'];

		if (!empty($organization_info['organisasjonsnummer']))
		{
			$postadresse	 = $organization_info['postadresse'];
			$organization	 = array(
				'customer_internal'				 => 0,
				'show_in_portal'				 => 1,
				'customer_ssn'					 => $ssn,
				'active'						 => 1,
				'organization_number'			 => $organization_number,
				'customer_identifier_type'		 => 'organization_number',
				'customer_organization_number'	 => $organization_number,
				'name'							 => $organization_info['navn'] . ' [ikke validert]',
				'shortname'						 => substr($organization_info['navn'], 0, 11),
				'street'						 => implode(' ', $postadresse['adresse']),
				'zip_code'						 => $postadresse['postnummer'],
				'city'							 => $postadresse['poststed'],
				'activity_id'					 => $first_activity,
				'homepage'						 => 'N/A',
				'phone'							 => 'N/A',
				'description'					 => 'N/A',
				'district'						 => 'N/A',
				'contacts'						 => array(
					array(
						'name'	 => $partial2['contact_name'],
						'email'	 => $partial2['contact_email'],
						'phone'	 => $partial2['contact_phone']
					)
				)
			);

			if ($organization_info['hjemmeside'])
			{
				$organization['homepage'] = $organization_info['hjemmeside'];
			}
		}
		else
		{
			return false;
		}

		$receipt = array();

		$errors = $this->organization_bo->validate($organization);

		if (!$errors)
		{
			/**
			 * Email won't validate
			 */
			$organization['email'] = 'N/A';

			/**
			 * TEMPORARY!!
			 * Bypassing acl on create
			 */
			$receipt = CreateObject('booking.soorganization')->add($organization);
			//				$receipt = $this->organization_bo->add($organization);
			$organization['id'] = $receipt['id'];
		}

		return $organization;
	}

	private function update_user_info($application, $external_login_info = array())
	{
		if (empty($external_login_info['ssn']))
		{
			return;
		}

		$user_id = CreateObject('booking.souser')->get_user_id($external_login_info['ssn']);
		if ($user_id)
		{
			$bo_user = CreateObject('booking.bouser');
			$user	 = $bo_user->read_single($user_id);

			$update_user = false;
			if ((empty($user['phone']) && $application['contact_phone']) || $user['phone'] != $application['contact_phone'])
			{
				$update_user = true;
				$user['phone'] = $application['contact_phone'];
			}
			if (empty($user['email']) && $application['contact_email'])
			{
				$update_user = true;
				$user['email'] = $application['contact_email'];
			}
			if ($external_login_info['street'])
			{
				$update_user = true;
				$user['street'] = $external_login_info['street'];
			}
			if ($external_login_info['zip_code'])
			{
				$update_user = true;
				$user['zip_code'] = $external_login_info['zip_code'];
			}
			if ($external_login_info['city'])
			{
				$update_user = true;
				$user['city'] = $external_login_info['city'];
			}

			if ($external_login_info['last_name'])
			{
				$update_user = true;
				$user['name'] = empty($external_login_info['middle_name']) ? "{$external_login_info['last_name']} {$external_login_info['first_name']}" :  "{$external_login_info['last_name']} {$external_login_info['first_name']} {$external_login_info['middle_name']}";
			}

			if ($update_user && !$bo_user->validate($user))
			{
				$bo_user->update($user);
			}
		}
	}
	public function confirm()
	{
		self::render_template_xsl('application_new_confirm', array());
	}

	public function edit()
	{
		$id = Sanitizer::get_var('id', 'int');
		$selected_app_id = Sanitizer::get_var('selected_app_id', 'int');
		$only_invoicing = Sanitizer::get_var('only_invoicing', 'bool');
		$hide_invoicing = Sanitizer::get_var('hide_invoicing', 'bool');

		if (!$id)
		{
			phpgw::no_access('booking', lang('missing id'));
		}

		// Use selected application ID if provided, otherwise use the original ID
		$edit_id = $selected_app_id ?: $id;
		$application = $this->bo->read_single($edit_id);

		// Get related applications if only_invoicing mode
		$related_application_ids = array();
		if ($only_invoicing && $this->combine_applications)
		{
			$related_info = $this->bo->so->get_related_applications($edit_id);
			$related_application_ids = $related_info['application_ids'];
		}

		if (!$application)
		{
			phpgw::no_access('booking', lang('missing entry. Id %1 is invalid', $edit_id));
		}

		$resource_participant_limit_gross = CreateObject('booking.soresource')->get_participant_limit($application['resources'], true);
		if (!empty($resource_participant_limit_gross['results'][0]['quantity']) && $resource_participant_limit_gross['results'][0]['quantity'] > 0)
		{
			$resource_participant_limit = $resource_participant_limit_gross['results'][0]['quantity'];
			Cache::message_set(lang('overridden participant limit is set to %1', $resource_participant_limit), 'message');
		}

		$activity_path = $this->activity_bo->get_path($application['activity_id']);
		$top_level_activity = $activity_path ? $activity_path[0]['id'] : 0;

		$this->check_application_assigned_to_current_user($application);

		$building_info = $this->bo->so->get_building_info($id);
		$application['building_id'] = $building_info['id'];
		$application['building_name'] = $building_info['name'];

		$errors = array();
		if ($_SERVER['REQUEST_METHOD'] == 'POST')
		{
			// Handle only_invoicing mode - update invoice info for all related applications
			if ($only_invoicing)
			{
				// Extract invoice-related fields from POST
				$invoice_fields = array(
					'customer_organization_id' => Sanitizer::get_var('customer_organization_id', 'int', 'POST'),
					'customer_organization_name' => Sanitizer::get_var('customer_organization_name', 'string', 'POST'),
					'customer_identifier_type' => Sanitizer::get_var('customer_identifier_type', 'string', 'POST'),
					'customer_ssn' => Sanitizer::get_var('customer_ssn', 'string', 'POST'),
					'customer_organization_number' => Sanitizer::get_var('customer_organization_number', 'string', 'POST'),
					'responsible_street' => Sanitizer::get_var('responsible_street', 'string', 'POST'),
					'responsible_zip_code' => Sanitizer::get_var('responsible_zip_code', 'string', 'POST'),
					'responsible_city' => Sanitizer::get_var('responsible_city', 'string', 'POST'),
				);

				// Apply invoice information to all related applications
				foreach ($related_application_ids as $app_id)
				{
					$related_app = $this->bo->read_single($app_id);
					$related_app = array_merge($related_app, $invoice_fields);
					$this->bo->update($related_app);
				}

				self::redirect(array('menuaction' => $this->url_prefix . '.show', 'id' => $id));
			}

			// Normal edit mode
			array_set_default($_POST, 'resources', array());
			array_set_default($_POST, 'accepted_documents', array());

			// Filter out invoice fields when hide_invoicing is true
			$fields_to_extract = $this->fields;
			if ($hide_invoicing)
			{
				$invoice_fields = array(
					'customer_organization_id',
					'customer_organization_name',
					'customer_identifier_type',
					'responsible_street',
					'responsible_zip_code',
					'responsible_city'
				);
				$fields_to_extract = array_diff_key($this->fields, array_flip($invoice_fields));
			}

			$application = array_merge($application, extract_values($_POST, $fields_to_extract));
			$application['message'] = Sanitizer::get_var('comment', 'html', 'POST');
			$this->agegroup_bo->extract_form_data($application);

			// Skip customer identifier extraction when hide_invoicing is true
			if (!$hide_invoicing)
			{
				$this->extract_customer_identifier($application);
			}

			if ($application['frontend_modified'] == '')
			{
				unset($application['frontend_modified']);
			}

			foreach ($_POST['from_'] as &$from)
			{
				$from = date("Y-m-d H:i:s", phpgwapi_datetime::date_to_timestamp($from));
			}
			foreach ($_POST['to_'] as &$to)
			{
				$to = date("Y-m-d H:i:s", phpgwapi_datetime::date_to_timestamp($to));
			}

			$application['dates'] = array_map(array($this, '_combine_dates'), $_POST['from_'], $_POST['to_']);

			$errors = $this->validate($application);

			if (!$errors)
			{
				$receipt = $this->bo->update($application);
				$this->bo->so->update_from_field($application['id']);

				/**
				 * Start dealing with the purchase_order..
				 */
				$purchase_order = array(
					'application_id' => $id,
					'status' => 0,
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
					createObject('booking.sopurchase_order')->add_purchase_order($purchase_order);
				}


				$this->bo->send_notification($application);
				self::redirect(array('menuaction' => $this->url_prefix . '.show', 'id' => $application['id']));
			}
		}
		$jqcal2 = createObject('phpgwapi.jqcal2');
		$jqcal2->add_listener('start_date', 'datetime', !empty($application['dates'][0]['from_']) ? strtotime($application['dates'][0]['from_']) : 0);
		$jqcal2->add_listener('end_date', 'datetime', !empty($application['dates'][0]['to_']) ? strtotime($application['dates'][0]['to_']) : 0);

		foreach ($application['dates'] as &$date)
		{
			$date['from_'] = pretty_timestamp($date['from_']);
			$date['to_'] = pretty_timestamp($date['to_']);
		}

		$this->flash_form_errors($errors);
		$this->set_case_officer($application);
		self::adddatetimepicker();

		$current_app = $this->flags['currentapp'] ? $this->flags['currentapp'] : 'booking';

		$application['resources_json'] = json_encode(array_map('intval', $application['resources']));
		$application['accepted_documents_json'] = json_encode($application['accepted_documents']);
		$application['cancel_link'] = self::link(array('menuaction' => $current_app . '.uiapplication.show', 'id' => $id));
		$activities = $this->activity_bo->fetch_activities();
		$activities = $activities['results'];
		$agegroups = $this->agegroup_bo->fetch_age_groups($top_level_activity, $include_inactive = true);
		$agegroups = $agegroups['results'];
		$audience = $this->audience_bo->fetch_target_audience($top_level_activity);
		$audience = $audience['results'];
		$this->install_customer_identifier_ui($application);
		$application['customer_identifier_types']['ssn'] = 'SSN';
		$application['audience_json'] = json_encode(array_map('intval', $application['audience']));

		if (Sanitizer::get_var('phpgw_return_as', 'string', 'GET') == 'json')
		{
			echo json_encode(
				array(
					'application' => $application,
					'activities' => $activities,
					'agegroups' => $agegroups,
					'audience' => $audience
				)
			);

			$this->phpgwapi_common->phpgw_exit();
		}
		$config = CreateObject('phpgwapi.config', 'booking')->read();

		if ($this->flags['currentapp'] != 'bookingfrontend')
		{
			self::rich_text_editor('field_agreement_requirements');
			$tabs = array();
			$tabs['generic'] = array('label' => lang('Application Edit'), 'link' => '#application_edit');
			$active_tab = 'generic';
			self::add_javascript('booking', 'base', 'application.js');
			$associations = $this->assoc_bo->so->read(array(
				'filters' => array('application_id' => $application['id']),
				'sort' => 'from_',
				'dir' => 'asc',
				'results' => 'all'
			));

			self::add_javascript('phpgwapi', 'dateformatter', 'dateformatter.js');

			if (!empty($config['activate_application_articles']))
			{
				if ($associations['total_records'] > 0)
				{
					self::add_javascript('bookingfrontend', 'base', 'purchase_order_show.js');
				}
				else
				{
					self::add_javascript('booking', 'base', 'purchase_order_edit.js');
				}
			}

			$application['tabs'] = phpgwapi_jquery::tabview_generate($tabs, $active_tab);
		}
		else
		{
			self::add_javascript('bookingfrontend', 'base', 'application.js');
		}

		phpgwapi_jquery::formvalidator_generate(array(
			'location',
			'date',
			'security',
			'file'
		), 'application_form');

		phpgwapi_js::getInstance()->validate_file('alertify', 'alertify.min', 'phpgwapi');
		phpgwapi_css::getInstance()->add_external_file('phpgwapi/js/alertify/css/alertify.min.css');
		phpgwapi_css::getInstance()->add_external_file('phpgwapi/js/alertify/css/themes/bootstrap.min.css');

		self::render_template_xsl('application_edit', array(
			'application' => $application,
			'activities' => $activities,
			'agegroups' => $agegroups,
			'audience' => $audience,
			'config' => $config,
			'tax_code_list'	=> json_encode(execMethod('booking.bogeneric.read', array('location_info' => array('type' => 'tax', 'order' => 'id')))),
			'only_invoicing' => $only_invoicing,
			'hide_invoicing' => $hide_invoicing,
		));
	}

	private function check_date_availability(&$allocation)
	{
		foreach ($allocation['dates'] as &$date)
		{
			$available = $this->bo->check_timespan_availability($allocation['resources'], $date['from_'], $date['to_']);
			$date['status'] = intval($available);
			$date['allocation_params'] = $this->event_for_date($allocation, $date['id']);
			$date['booking_params'] = $this->event_for_date($allocation, $date['id']);
			$date['event_params'] = $this->event_for_date($allocation, $date['id']);
		}
	}

	private function event_for_date($application, $date_id)
	{
		$date = null;
		foreach ($application['dates'] as $d)
		{
			if ($d['id'] == $date_id)
			{
				$date = $d;
				break;
			}
		}
		$event = array();
		$event[] = array('from_', pretty_timestamp($date['from_']));
		$event[] = array('to_', pretty_timestamp($date['to_']));
		$event[] = array('cost', '0');
		$event[] = array('application_id', $application['id']);
		$event[] = array('reminder', '0');
		$copy = array(
			'activity_id',
			'name',
			'organizer',
			'homepage',
			'description',
			'equipment',
			'contact_name',
			'contact_email',
			'contact_phone',
			'activity_id',
			'building_id',
			'building_name',
			'customer_identifier_type',
			'customer_ssn',
			'customer_organization_number',
			'customer_organization_id',
			'customer_organization_name'
		);
		foreach ($copy as $f)
		{
			//				$event[] = array($f, htmlentities(html_entity_decode($application[$f])), ENT_QUOTES | ENT_SUBSTITUTE);
			$event[] = array($f, html_entity_decode((string)$application[$f]));
		}
		foreach ($application['agegroups'] as $ag)
		{
			$event[] = array('male[' . $ag['agegroup_id'] . ']', $ag['male']);
			$event[] = array('female[' . $ag['agegroup_id'] . ']', $ag['female']);
		}
		foreach ($application['audience'] as $a)
		{
			$event[] = array('audience[]', $a);
		}
		foreach ($application['resources'] as $r)
		{
			$event[] = array('resources[]', $r);
		}
		return json_encode($event, JSON_HEX_QUOT);
	}

	private function event_for_date_combined($application, $combined_date)
	{
		$event = array();
		$event[] = array('from_', pretty_timestamp($combined_date['from_']));
		$event[] = array('to_', pretty_timestamp($combined_date['to_']));
		$event[] = array('cost', '0');
		$event[] = array('application_id', $application['id']);
		$event[] = array('reminder', '0');
		$copy = array(
			'activity_id',
			'name',
			'organizer',
			'homepage',
			'description',
			'equipment',
			'contact_name',
			'contact_email',
			'contact_phone',
			'building_id',
			'building_name',
			'customer_identifier_type',
			'customer_ssn',
			'customer_organization_number',
			'customer_organization_id',
			'customer_organization_name'
		);
		foreach ($copy as $f)
		{
			$event[] = array($f, html_entity_decode((string)$application[$f]));
		}
		if (!empty($application['agegroups']))
		{
			foreach ($application['agegroups'] as $ag)
			{
				$event[] = array('male[' . $ag['agegroup_id'] . ']', $ag['male']);
				$event[] = array('female[' . $ag['agegroup_id'] . ']', $ag['female']);
			}
		}
		if (!empty($application['audience']))
		{
			foreach ($application['audience'] as $a)
			{
				$event[] = array('audience[]', $a);
			}
		}
		// Use the resources from the specific combined date (which belong to this application)
		foreach ($combined_date['resources'] as $r)
		{
			$event[] = array('resources[]', $r);
		}
		return json_encode($event, JSON_HEX_QUOT);
	}

	protected function extract_display_in_dashboard_value()
	{
		$val = Sanitizer::get_var('display_in_dashboard', 'int', 'POST', 0);
		if ($val <= 0)
		{
			return false;
		}
		if ($val >= 1)
		{
			return true;
		}
		return false; //Not that I think that it is necessary to return here too, but who knows, I might have overlooked something.
	}

	private function _get_pdf_header($application, $config, $preview)
	{
		$dateformat	 = $this->userSettings['preferences']['common']['dateformat'];
		$date		 = $this->phpgwapi_common->show_date(time(), $dateformat);
		$pdf = CreateObject('phpgwapi.pdf');

		$pdf->ezSetMargins(50, 70, 50, 50);
		$pdf->selectFont('Helvetica');

		// put a line top and bottom on all the pages
		$all = $pdf->openObject();
		$pdf->saveState();

		//			if (!empty($this->serverSettings['logo_url']))
		{
			//cheating...
			$footerlogoimg = PHPGW_SERVER_ROOT . "/phpgwapi/templates/bookingfrontend/img/logo-kristiansand.png";
			//		_debug_array($footerlogoimg);die();
			//		$pdf->addJpegFromFile($footerlogoimg, 40, 800, 80);
			$pdf->addPngFromFile($footerlogoimg, 45, 780, 80);
			$pdf->ezSetDy(-20);
			//		$pdf->ezImage($footerlogoimg,$pad = 0,$width = 60,$resize = '',$just = 'left',$border = '');
		}


		$pdf->setStrokeColor(0, 0, 0, 1);
		$pdf->line(20, 40, 578, 40);
		//	$pdf->line(20,820,578,820);
		//	$pdf->addText(50,823,6,lang('order'));
		$pdf->addText(50, 28, 6, $config['org_name']);
		$pdf->addText(300, 28, 6, $date);

		if ($preview)
		{
			$pdf->setColor(1, 0, 0);
			$pdf->addText(200, 400, 40, lang('preview'), -10);
			$pdf->setColor(1, 0, 0);
		}

		$pdf->restoreState();
		$pdf->closeObject();
		// note that object can be told to appear on just odd or even pages by changing 'all' to 'odd'
		// or 'even'.
		$pdf->addObject($all, 'all');

		//			$pdf->ezSetDy(-100);

		$pdf->ezStartPageNumbers(500, 28, 6, 'right', '{PAGENUM} ' . lang('of') . ' {TOTALPAGENUM}', 1);

		$organisation	 = '';

		if (isset($config['org_name']))
		{
			$organisation = $config['org_name'];
		}
		if (isset($config['department']))
		{
			$department = $config['department'];
		}

		$data = array(
			array(
				'col1'	 => lang('application') . " <b>{$application['id']}</b>",
				'col2'	 => lang('date') . ": {$date}"
			)
		);

		$pdf->ezTable($data, array('col1' => '', 'col2' => ''), '', array(
			'showHeadings'	 => 0,
			'shaded'		 => 0,
			'xPos'			 => 'left',
			'xOrientation'	 => 'right',
			'width'			 => 500,
			'gridlines'		 => EZ_GRIDLINE_ALL,
			'cols'			 => array(
				'col1'	 => array('justification' => 'right', 'width' => 250, 'justification' => 'left'),
				'col2'	 => array('justification' => 'right', 'width' => 250, 'justification' => 'left'),
			)
		));

		$from_name = $this->userSettings['fullname'];

		$data = array(
			array(
				'col1'	 => "{$organisation}\n{$department}\nOrg.nr: {$config['org_unit_id']}",
				'col2'	 => "Saksbehandler: {$from_name}" //\nRessursnr.: {$ressursnr}"
			),
		);

		$pdf->ezTable($data, array('col1' => '', 'col2' => ''), '', array(
			'showHeadings'	 => 0,
			'shaded'		 => 0,
			'xPos'			 => 'left',
			'xOrientation'	 => 'right',
			'width'			 => 500,
			'gridlines'		 => EZ_GRIDLINE_ALL,
			'cols'			 => array(
				'col1'	 => array('justification' => 'right', 'width' => 250, 'justification' => 'left'),
				'col2'	 => array('justification' => 'right', 'width' => 250, 'justification' => 'left'),
			)
		));

		return $pdf;
	}

	private function _get_pdf_1($application, $config, $export_text, $preview)
	{

		set_time_limit(1800);

		$pdf = $this->_get_pdf_header($application, $config, $preview);


		$pdf->ezSetDy(-20);
		$pdf->selectFont('Helvetica-Bold');
		$pdf->ezText($export_text['title'], 14);
		$pdf->selectFont('Helvetica');

		$html2text	 = createObject('phpgwapi.html2text', $export_text['body']);
		$text		 = trim($html2text->getText());

		$pdf->ezSetDy(-20);
		$pdf->ezText($text, 12);

		return $pdf;
	}

	private function _get_pdf_2($application, $config, $export_text, $preview)
	{
		$pdf = $this->_get_pdf_header($application, $config, $preview);

		$pdf->ezSetDy(-20);
		$pdf->selectFont('Helvetica-Bold');
		$pdf->ezText($export_text['title'], 14);
		$pdf->selectFont('Helvetica');

		$html2text	 = createObject('phpgwapi.html2text', $export_text['body']);
		$text		 = trim($html2text->getText());

		$pdf->ezSetDy(-20);
		$pdf->ezText($text, 12);

		return $pdf;
	}

	public function export_pdf()
	{
		//			$cases = createObject('booking.public360')->get_cases('2022000052');
		//			_debug_array($cases);
		//			die();


		$id = Sanitizer::get_var('id', 'int');
		if (!$id)
		{
			phpgw::no_access('booking', lang('missing id'));
		}
		$config	= CreateObject('phpgwapi.config', 'property')->read();
		$application = $this->bo->read_single($id);
		$this->set_case_officer($application);

		if (!$application['case_officer']['is_current_user'])
		{
			phpgw::no_access('booking', lang('not case officer'));
		}

		$preview = Sanitizer::get_var('preview', 'bool');

		$this->flags['noheader']	 = true;
		$this->flags['nofooter']	 = true;
		$this->flags['xslt_app']	 = false;
		Settings::getInstance()->update('flags', ['noheader' => true, 'nofooter' => true, 'xslt_app' => false]);


		$lang_application = lang('application');

		$export_text1 = $this->bo->get_export_text1($application, $config);
		$export_text2 = $this->bo->get_export_text2($application, $config);

		$pdf1 = $this->_get_pdf_1($application, $config, $export_text1, $preview);
		$file_data1 = $pdf1->ezOutput();
		$pdf2 = $this->_get_pdf_2($application, $config, $export_text2, $preview);
		$file_data2 = $pdf2->ezOutput();

		$file_name1 = "{$lang_application}_{$application['id']}.pdf";
		$file_name2 = "{$lang_application}_{$application['id']}_2.pdf";

		if ($preview)
		{
			$pdf_preview_alternate = Cache::session_get('booking', 'pdf_preview_alternate');
			if (empty($pdf_preview_alternate))
			{
				Cache::session_set('booking', 'pdf_preview_alternate', 1);
				$pdf1->print_pdf($file_data1, "{$lang_application}_{$application['id']}_1");
			}
			else
			{
				Cache::session_set('booking', 'pdf_preview_alternate', 0);
				$pdf1->print_pdf($file_data2, "{$lang_application}_{$application['id']}_2");
			}
		}
		else
		{
			$location_id = $this->locations->get_id('booking', 'run');
			$custom_config = CreateObject('admin.soconfig', $location_id);
			$method = $custom_config->config_data['common_archive']['method'];

			if ($method)
			{
				$archive = createObject("booking.{$method}");

				$files = array();
				$files[] = array(
					'file_name' => $file_name1,
					'file_data' => $file_data1
				);

				unset($file_data1);

				$sodocument_application = CreateObject('booking.sodocument_application');

				$submitted_files = $sodocument_application->read(array('filters' => array('owner_id' => $application['id']), 'results' => 'all'));

				foreach ($submitted_files['results'] as $submitted_file)
				{
					$document = $sodocument_application->read_single($submitted_file['id']);

					$file_content = file_get_contents($document['filename']);

					$files[] = array(
						'file_name'	 => basename($document['filename']),
						'file_data' => $file_content ? $file_content : 'Dummytext'
					);
					unset($file_content);
				}

				$attachments = $this->bo->get_related_files($application);

				foreach ($attachments as $attachment)
				{
					$file_content = file_get_contents($attachment['file']);
					$files[] = array(
						'file_name' => $attachment['name'],
						'file_data' => $file_content ? $file_content : 'Dummytext'
					);
				}

				unset($file_content);

				/**
				 * Add the outgoing file at the end of the file-list
				 */
				$files[] = array(
					'file_name' => $file_name2,
					'file_data' => $file_data2
				);

				$resourcename = implode(", ", $this->bo->get_resource_name($application['resources']));

				if (!empty($application['customer_organization_name']))
				{
					$customer_name = $application['customer_organization_name'];
				}
				else
				{
					$customer_name = $application['contact_name'];
				}

				$case_title = "{$application['building_name']}/{$resourcename} – utleie til arrangement – {$customer_name} - ref.nr. {$application['id']}";

				$result = $archive->export_data(
					array(
						$case_title,
						$export_text1['title'],
						$export_text2['title']
					),
					$application,
					$files
				);

				//update application with external_archive_key
				if (!empty($result['external_archive_key']))
				{
					$this->bo->update_external_archive_reference($application['id'], $result['external_archive_key']);
				}
				else
				{
					Cache::message_set('overføring feilet', 'error');
				}
			}
			else
			{
				Cache::message_set('integrasjonsmetode er ikke konfigurert', 'error');
			}
			self::redirect(array('menuaction' => $this->url_prefix . '.show', 'id' => $application['id'], 'return_after_action' => true));
		}
	}
	public function show()
	{
		$id = Sanitizer::get_var('id', 'int');
		if (!$id)
		{
			phpgw::no_access('booking', lang('missing id'));
		}

		$template_set = $this->userSettings['preferences']['common']['template_set'] ?? '';
		if (in_array($template_set, ['digdir', 'pure']))
		{
			\phpgw::redirect_link('/booking/view/applications/' . $id);
			return;
		}

		// Check if we should open the approve modal after allocation creation
		$open_approve_modal = Sanitizer::get_var('open_approve_modal', 'int', 'GET', 0);

		// Check if we should show recurring allocation summary after approval
		$show_recurring_summary = Sanitizer::get_var('show_recurring_summary', 'int', 'GET', 0);

		$application = $this->bo->read_single($id);

		if (!$application)
		{
			phpgw::no_access('booking', lang('missing entry. Id %1 is invalid', $id));
		}

		// Initialize variables for combined display
		$combined_applications = array();
		$combined_resources = array();
		$application_count = 1;
		$related_info = array('application_ids' => array($id), 'parent_id' => null, 'total_count' => 1);

		// Get related applications (parent + children) for combined display only if combining is enabled
		if ($this->combine_applications)
		{
			$related_info = $this->bo->so->get_related_applications($id);
			$application_count = $related_info['total_count'];
		}

		// Fetch all related applications
		foreach ($related_info['application_ids'] as $app_id)
		{
			if ($app_id == $id)
			{
				$combined_applications[$app_id] = $application;
			}
			else if ($this->combine_applications)
			{
				$related_app = $this->bo->read_single($app_id);
				if ($related_app)
				{
					$combined_applications[$app_id] = $related_app;
				}
			}
		}

		// Combine dates from all applications, keeping original resource associations
		$combined_dates_with_resources = array();
		foreach ($combined_applications as $app_id => $app)
		{
			if (!empty($app['dates']) && !empty($app['resources']))
			{
				foreach ($app['dates'] as $date)
				{
					// Create unique entry for each application's date, don't combine by time
					$unique_key = $app_id . '_' . $date['from_'] . '_' . $date['to_'];
					$combined_dates_with_resources[$unique_key] = array(
						'from_' => $date['from_'],
						'to_' => $date['to_'],
						'id' => $date['id'],
						'resources' => $app['resources'], // Keep original resources for this specific application
						'application_ids' => array($app_id),
						'application_id' => $app_id, // Add direct application_id for easier template access
						'application_name' => $app['name'], // Add application name for potential display
						'equipment' => $app['equipment'] // Add equipment for display
					);
				}
			}
		}

		// Sort by date
		uasort($combined_dates_with_resources, function ($a, $b)
		{
			return strtotime($a['from_']) - strtotime($b['from_']);
		});

		// Add resource names for each date
		foreach ($combined_dates_with_resources as &$date_info)
		{
			if (!empty($date_info['resources']))
			{
				$resource_names = $this->bo->so->get_resource_name($date_info['resources']);
				$date_info['resource_names'] = is_array($resource_names) ? implode(', ', $resource_names) : '';
				$date_info['resource_list'] = $resource_names; // Keep array for potential future use
			}
			else
			{
				$date_info['resource_names'] = '';
				$date_info['resource_list'] = array();
			}
		}

		// Create summary information for multiple applications only if combining is enabled
		$application['related_applications_info'] = array();
		if ($this->combine_applications && $application_count > 1)
		{
			// Check if current user is the case officer (same for all combined applications)
			$current_account_id = $this->current_account_id();
			$is_case_officer = false;
			if (!empty($application['case_officer_id']) && !empty($current_account_id))
			{
				$is_case_officer = ($application['case_officer_id'] == $current_account_id);
			}
			$application['is_case_officer'] = $is_case_officer;

			foreach ($combined_applications as $app_id => $app)
			{
				$date_ranges = array();
				if (!empty($app['dates']))
				{
					foreach ($app['dates'] as $date)
					{
						$date_ranges[] = pretty_timestamp($date['from_']) . ' - ' . pretty_timestamp($date['to_']);
					}
				}
				$resource_names = !empty($app['resources']) ? $this->bo->so->get_resource_name($app['resources']) : array();

				$application['related_applications_info'][] = array(
					'id' => $app_id,
					'name' => $app['name'],
					'status' => $app['status'],
					'date_ranges' => $date_ranges,
					'resource_names' => is_array($resource_names) ? $resource_names : array(),
					'created' => pretty_timestamp($app['created']),
					'equipment' => $app['equipment'],
					'description' => $app['description'],
					'agegroups' => !empty($app['agegroups']) ? $app['agegroups'] : array()
				);
			}
		}

		// Store combined data for display purposes only - don't modify the actual application dates
		$application['combined_dates'] = array_values($combined_dates_with_resources);
		$application['related_application_count'] = $application_count;
		$application['parent_id'] = $related_info['parent_id'];

		// Generate parameters for Create buttons for each combined date
		foreach ($application['combined_dates'] as &$combined_date)
		{
			// Get the application that owns this date
			$owner_app_id = $combined_date['application_ids'][0];
			$owner_application = $combined_applications[$owner_app_id];

			// Check availability using the date's actual resources
			$available = $this->bo->check_timespan_availability($combined_date['resources'], $combined_date['from_'], $combined_date['to_']);
			$combined_date['status'] = intval($available);

			// Generate parameters using the owner application data and this specific date
			$combined_date['allocation_params'] = $this->event_for_date_combined($owner_application, $combined_date);
			$combined_date['booking_params'] = $this->event_for_date_combined($owner_application, $combined_date);
			$combined_date['event_params'] = $this->event_for_date_combined($owner_application, $combined_date);
		}

		// Collect all unique resources
		foreach ($combined_applications as $app)
		{
			if (!empty($app['resources']))
			{
				foreach ($app['resources'] as $resource_id)
				{
					if (!in_array($resource_id, $combined_resources))
					{
						$combined_resources[] = $resource_id;
					}
				}
			}
		}
		$application['resources'] = $combined_resources;

		// Get purchase orders from all related applications for articles_container only if combining is enabled
		if ($this->combine_applications && $application_count > 1)
		{
			// Create a mock applications array to pass to get_purchase_order
			$combined_app_results = array('results' => array());
			foreach ($combined_applications as $app_id => $app)
			{
				$combined_app_results['results'][] = array('id' => $app_id);
			}
			$this->bo->so->get_purchase_order($combined_app_results);
			// Extract orders for the articles_container
			$application['combined_orders'] = array();
			foreach ($combined_app_results['results'] as $app)
			{
				if (!empty($app['orders']))
				{
					$application['combined_orders'] = array_merge($application['combined_orders'], $app['orders']);
				}
			}
		}

		$resource_participant_limit_gross = CreateObject('booking.soresource')->get_participant_limit($application['resources'], true);
		if (!empty($resource_participant_limit_gross['results'][0]['quantity']) && $resource_participant_limit_gross['results'][0]['quantity'] > 0)
		{
			$resource_participant_limit = $resource_participant_limit_gross['results'][0]['quantity'];
			Cache::message_set(lang('overridden participant limit is set to %1', $resource_participant_limit), 'message');
		}

		$activity_path = $this->activity_bo->get_path($application['activity_id']);
		$top_level_activity = $activity_path ? $activity_path[0]['id'] : 0;
		$tabs = array();
		$tabs['generic'] = array('label' => lang('Application'), 'link' => '#application');
		$active_tab = 'generic';

		if ($_SERVER['REQUEST_METHOD'] == 'POST')
		{
			if ($_POST['create'])
			{
				self::redirect(array('menuaction' => $this->url_prefix . '.show', 'id' => $application['id']));
			}

			$update = false;
			$notify = false;
			$is_comment_reply = false; // true only for an explicit case-officer comment reply
			$recurring_summary = null; // Track when recurring allocations are created

			$return_after_action = false;

			if ($application['frontend_modified'] == '')
			{
				unset($application['frontend_modified']);
			}

			if (array_key_exists('internal_note_content', $_POST))
			{
				$internal_note_content = Sanitizer::get_var('internal_note_content', 'string');
				$this->add_internal_note($application['id'], $internal_note_content);
				self::redirect(array('menuaction' => $this->url_prefix . '.show', 'id' => $application['id'], 'return_after_action' => true));
			}

			if (array_key_exists('message_recipient', $_POST))
			{
				$message_recipient = Sanitizer::get_var('message_recipient', 'int');
				$message_subject = Sanitizer::get_var('message_subject', 'string');
				$message_content = Sanitizer::get_var('message_content', 'string');
				createobject('messenger.somessenger')->send_message(array(
					'to' => $message_recipient,
					'subject' => $message_subject,
					'content' => $message_content
				));
				self::redirect(array('menuaction' => $this->url_prefix . '.show', 'id' => $application['id'], 'return_after_action' => true));
			}

			if (array_key_exists('assign_to_new_user', $_POST))
			{
				$update = $this->assign_to_new_user($application, Sanitizer::get_var('assign_to_new_user', 'int'));
				if ($application['status'] == 'NEW')
				{
					$application['status'] = 'PENDING';
				}
				$return_after_action = true;
			}
			else if (array_key_exists('assign_to_user', $_POST))
			{
				$update = $this->assign_to_current_user($application);
				if ($application['status'] == 'NEW')
				{
					$application['status'] = 'PENDING';
				}
				$return_after_action = true;
			}
			else if (isset($_POST['unassign_user']))
			{
				if ($this->unassign_current_user($application))
				{
					$this->set_display_in_dashboard($application, true, array('force' => true));
					$update = true;
				}
				$return_after_action = true;
			}
			else if (isset($_POST['display_in_dashboard']))
			{
				$this->check_application_assigned_to_current_user($application);
				$update = $this->set_display_in_dashboard($application, $this->extract_display_in_dashboard_value());
				$return_after_action = true;
			}
			else if (isset($_POST['status']))
			{
				$this->check_application_assigned_to_current_user($application);
				$new_status = Sanitizer::get_var('status', 'string', 'POST');
				$application['status'] = $new_status;

				// Get related applications for combined handling only if combining is enabled
				if ($this->combine_applications)
				{
					$related_info = $this->bo->so->get_related_applications($application['id']);
				}

				// PRE-APPROVAL CHECK: If approving a combined application and the primary has no associations,
				// promote an approved child to be the new primary BEFORE the approval workflow starts
				if ($new_status == 'ACCEPTED' && $this->combine_applications && !empty($related_info['application_ids']))
				{
					// First, identify the true primary (self-referencing parent_id)
					$true_primary_id = null;
					$true_primary_has_associations = false;

					foreach ($related_info['application_ids'] as $related_app_id)
					{
						$app = $this->bo->read_single($related_app_id);
						if ($app && isset($app['parent_id']) && $app['parent_id'] == $app['id'])
						{
							// This is the true primary
							$true_primary_id = $app['id'];
							$test = $this->assoc_bo->so->read(array('filters' => array('application_id' => $true_primary_id), 'results' => 'all'));
							$true_primary_has_associations = !empty($test['results']);
							break;
						}
					}

					// If primary has no associations, find first child that does and promote it
					if ($true_primary_id && !$true_primary_has_associations)
					{
						$first_approved_child_id = null;

						foreach ($related_info['application_ids'] as $related_app_id)
						{
							if ($related_app_id != $true_primary_id)
							{
								$test = $this->assoc_bo->so->read(array('filters' => array('application_id' => $related_app_id), 'results' => 'all'));
								if (!empty($test['results']))
								{
									// This child has associations, promote it to primary
									$first_approved_child_id = $related_app_id;
									break;
								}
							}
						}

						// Swap parent_id relationships if we found an approved child
						if ($first_approved_child_id)
						{
							// Make the approved child the new primary (self-reference)
							$new_primary = $this->bo->read_single($first_approved_child_id);
							if ($new_primary)
							{
								$new_primary['parent_id'] = $first_approved_child_id;
								$this->bo->update($new_primary);

								// Update all other applications to point to the new primary
								foreach ($related_info['application_ids'] as $related_app_id)
								{
									if ($related_app_id != $first_approved_child_id)
									{
										$child = $this->bo->read_single($related_app_id);
										if ($child)
										{
											$child['parent_id'] = $first_approved_child_id;
											$this->bo->update($child);
										}
									}
								}

								// Add comment to explain the reorganization
								$this->add_comment($new_primary, 'Søknad ble automatisk omorganisert: ny hovedsøknad etter at tidligere hovedsøknad #' . $true_primary_id . ' ikke hadde tildelinger.');

								// If we're viewing the old primary, reload to get the updated application
								if ($application['id'] == $true_primary_id)
								{
									$application = $this->bo->read_single($application['id']);
									// Restore status from POST (reload from DB loses it)
									$application['status'] = $new_status;
								}
								else if ($application['id'] == $first_approved_child_id)
								{
									$application = $this->bo->read_single($application['id']);
									// Restore status from POST (reload from DB loses it)
									$application['status'] = $new_status;
								}
							}
						}
					}
				}

				if ($application['status'] == 'REJECTED')
				{
					$rejection_reason = Sanitizer::get_var('rejection_reason', 'html', 'POST');

					// The reject dialog requires a reason. Its editor posts markup such as
					// "<p><br></p>" or "<p>&nbsp;</p>" when it shows no text, so only the text
					// counts. A form without the field (the base template's reject button)
					// is let through as before.
					$rejection_text = html_entity_decode(strip_tags((string)$rejection_reason), ENT_QUOTES | ENT_HTML5, 'UTF-8');
					if (array_key_exists('rejection_reason', $_POST) && preg_replace('/[\s\x{00A0}\x{200B}\x{FEFF}]+/u', '', $rejection_text) === '')
					{
						Cache::message_set(lang('Field %1 is required', lang('Reason for rejection')), 'error');
						self::redirect(array('menuaction' => $this->url_prefix . '.show', 'id' => $application['id']));
					}

					if ($rejection_reason)
					{
						$application['comment'] = $rejection_reason;
						$this->add_comment($application, $rejection_reason);
					}

					// Handle all related applications only if combining is enabled
					if ($this->combine_applications && !empty($related_info['application_ids']))
					{
						foreach ($related_info['application_ids'] as $related_app_id)
						{
							if ($related_app_id != $application['id'])
							{
								$related_app = $this->bo->read_single($related_app_id);
								if ($related_app)
								{
									$related_app['status'] = 'REJECTED';
									if ($rejection_reason)
									{
										$related_app['comment'] = $rejection_reason;
										$this->add_comment($related_app, $rejection_reason);
									}
									$this->bo->update($related_app);
								}
							}

							// Set inactive for all associations of each application
							$test = $this->assoc_bo->so->read(array('filters' => array('application_id' => $related_app_id), 'results' => 'all'));
							foreach ($test['results'] as $app)
							{
								$this->bo->so->set_inactive($app['id'], $app['type']);
							}
						}
					}
					else
					{
						// Fallback for single applications
						$test = $this->assoc_bo->so->read(array('filters' => array('application_id' => $application['id']), 'results' => 'all'));
						foreach ($test['results'] as $app)
						{
							$this->bo->so->set_inactive($app['id'], $app['type']);
						}
					}
				}

				if ($application['status'] == 'ACCEPTED')
				{
					$acceptance_message = Sanitizer::get_var('acceptance_message', 'html', 'POST');
					if ($acceptance_message)
					{
						$application['comment'] = $acceptance_message;
						$this->add_comment($application, $acceptance_message);
					}

					// Handle recurring allocations creation for approved applications
					if (!empty($application['recurring_info']))
					{
						$recurring_summary = $this->create_recurring_allocations_on_approval($application);
					}

					// Handle all related applications only if combining is enabled
					if ($this->combine_applications && !empty($related_info['application_ids']))
					{
						foreach ($related_info['application_ids'] as $related_app_id)
						{
							// Check if this application has any associations (allocations/events/bookings)
							$test = $this->assoc_bo->so->read(array('filters' => array('application_id' => $related_app_id), 'results' => 'all'));
							$has_associations = !empty($test['results']);

							if ($related_app_id != $application['id'])
							{
								$related_app = $this->bo->read_single($related_app_id);
								if ($related_app)
								{
									// Only approve if the application has created associations
									if ($has_associations)
									{
										$related_app['status'] = 'ACCEPTED';
										if ($acceptance_message)
										{
											$related_app['comment'] = $acceptance_message;
											$this->add_comment($related_app, $acceptance_message);
										}
									}
									else
									{
										// Reject applications with no allocations/events
										$related_app['status'] = 'REJECTED';
										$rejection_comment = 'Automatisk avslått: Ingen tildelinger ble opprettet for denne søknaden.';
										$related_app['comment'] = $rejection_comment;
										$this->add_comment($related_app, $rejection_comment);
									}
									$this->bo->update($related_app);
								}
							}
							else
							{
								// Handle the current application (the one being approved from)
								if (!$has_associations)
								{
									$application['status'] = 'REJECTED';
									$rejection_comment = 'Automatisk avslått: Ingen tildelinger ble opprettet for denne søknaden.';
									$application['comment'] = $rejection_comment;
									$this->add_comment($application, $rejection_comment);
								}
								else
								{
									// Explicitly set status to ACCEPTED for current app with associations
									$application['status'] = 'ACCEPTED';
									if ($acceptance_message)
									{
										$application['comment'] = $acceptance_message;
										$this->add_comment($application, $acceptance_message);
									}
								}
							}

							// Set active for all associations of each application (only if they exist)
							if ($has_associations)
							{
								foreach ($test['results'] as $app)
								{
									$this->bo->so->set_active($app['id'], $app['type']);
								}
							}
						}
					}
					else
					{
						// Fallback for single applications
						$test = $this->assoc_bo->so->read(array('filters' => array('application_id' => $application['id']), 'results' => 'all'));
						foreach ($test['results'] as $app)
						{
							$this->bo->so->set_active($app['id'], $app['type']);
						}
					}
				}
				else
				{
					// Handle all other status changes (NEW, PENDING, etc.) for related applications
					if ($this->combine_applications && !empty($related_info['application_ids']))
					{
						foreach ($related_info['application_ids'] as $related_app_id)
						{
							if ($related_app_id != $application['id'])
							{
								$related_app = $this->bo->read_single($related_app_id);
								if ($related_app)
								{
									$related_app['status'] = $new_status;
									$this->bo->update($related_app);
								}
							}
						}
					}
				}

				$update = true;
				// For rejected or accepted status, only notify if checkbox is checked
				// For combined applications with mixed results, send email if either checkbox is checked
				$send_acceptance_checked = Sanitizer::get_var('send_acceptance_email', 'bool', 'POST');
				$send_rejection_checked = Sanitizer::get_var('send_rejection_email', 'bool', 'POST');

				if ($this->combine_applications && !empty($related_info['application_ids']) && count($related_info['application_ids']) > 1)
				{
					// Combined application: send email if either checkbox is checked
					// (email will show mixed results - some accepted, some rejected)
					$notify = $send_acceptance_checked || $send_rejection_checked;
				}
				else
				{
					// Single application: match checkbox to status
					if ($application['status'] == 'REJECTED')
					{
						$notify = $send_rejection_checked;
					}
					else if ($application['status'] == 'ACCEPTED')
					{
						$notify = $send_acceptance_checked;
					}
					else
					{
						$notify = true;
					}
				}
				$return_after_action = true;
			}
			else if ($_FILES)
			{
				/** Start attachment * */
				$document_application = createObject('booking.uidocument_application');

				$oldfiles = $document_application->bo->so->read(array('filters' => array('owner_id' => $application['id']), 'results' => 'all'));
				$files = $this->get_files_from_post();
				$file_exist = false;

				if ($oldfiles['results'])
				{
					foreach ($oldfiles['results'] as $old_file)
					{
						if ($old_file['name'] == $files['name']['name'])
						{
							$file_exist = true;
							Cache::message_set(lang('file exists'), 'error');
							break;
						}
					}
				}

				$document = array(
					'category' => 'other',
					'owner_id' => $application['id'],
					'files' => $this->get_files_from_post()
				);
				$document_errors = $document_application->bo->validate($document);

				if (!$document_errors && !$file_exist)
				{
					try
					{
						booking_bocommon_authorized::disable_authorization();
						$document_receipt = $document_application->bo->add($document);
					}
					catch (booking_unauthorized_exception $e)
					{
						Cache::message_set(lang('Could not add object due to insufficient permissions'), 'error');
					}
				}

				/** End attachment * */
			}

			/**
			 * Sigurd 1/5-2018: har på forespørsel fra Lindås flyttet comment ut i egen blokk - sjekk om det får utilsiktede konskveser.
			 */
			if ($_POST['comment'])
			{
				$application['comment'] = Sanitizer::get_var('comment', 'html', 'POST');
				$this->add_comment($application, $application['comment']);
				$update = true;
				$notify = true;
				$is_comment_reply = true; // explicit reply to applicant — must email regardless of PENDING status
				$return_after_action = true;
			}

			if ($update)
			{
				// Remove combined_dates before saving to prevent duplication in database
				$application_to_save = $application;
				unset($application_to_save['combined_dates']);
				$receipt = $this->bo->update($application_to_save);
			}

			if ($notify)
			{
				$log_msg = '';
				$_application = $application;
				$_application['status'] = Sanitizer::get_var('status', 'string', 'POST');

				// Use group notification for combined applications
				if ($this->combine_applications && !empty($related_info['application_ids']) && count($related_info['application_ids']) > 1)
				{
					$recipient = $this->sendGroupNotification($related_info['application_ids'], $_application);
				}
				else
				{
					// Single application notification — pass the comment-reply flag so a
					// case-officer reply bypasses the PENDING email-skip and renders the comment body.
					$recipient = $this->bo->send_notification($_application, false, false, $is_comment_reply);
				}

				if ($recipient)
				{
					$log_msg .= "Epost er sendt til {$recipient}";
				}
				if (Sanitizer::get_var('status', 'string', 'POST'))
				{
					$log_msg .= "\nStatus: " . strtolower(lang($application['status']));
				}

				if ($log_msg)
				{
					Cache::message_set($log_msg);
					$this->add_comment($application, $log_msg);
					$this->bo->update($application);
				}
			}

			// Add recurring summary to redirect only when recurring allocations were created during approval
			$redirect_params = array('menuaction' => $this->url_prefix . '.show', 'id' => $application['id'], 'return_after_action' => $return_after_action);
			if (!empty($recurring_summary) && isset($_POST['status']) && Sanitizer::get_var('status', 'string', 'POST') == 'ACCEPTED')
			{
				// Show modal with the recurring allocation creation summary
				$redirect_params['show_recurring_summary'] = 1;
			}

			self::redirect($redirect_params);
		}

		$application['dashboard_link'] = self::link(array('menuaction' => 'booking.uidashboard.index'));
		$application['applications_link'] = self::link(array('menuaction' => 'booking.uiapplication.index'));
		$application['edit_link'] = self::link(array(
			'menuaction' => 'booking.uiapplication.edit',
			'id' => $application['id']
		));
		$building_info = $this->bo->so->get_building_info($id);
		$application['building_id'] = $building_info['id'];
		$application['building_name'] = $building_info['name'];

		$cal_date = strtotime($application['dates'][0]['from_']);
		$cal_date = date('Y-m-d', $cal_date);

		$application['schedule_link'] = self::link(array(
			'menuaction' => 'bookingfrontend.uibuilding.schedule',
			'id' => $building_info['id'],
			'backend' => true,
			'date' => $cal_date
		));

		//manipulating the link. we want to use the frontend module instead of backend for displaying the schedule
		$pos = strpos($application['schedule_link'], '/index.php');
		$application['schedule_link'] = substr_replace($application['schedule_link'], 'bookingfrontend/', $pos + 1, 0);

		$simple = false;
		$resource_ids = '';
		foreach ($application['resources'] as $res)
		{
			$resource_ids = $resource_ids . '&filter_id[]=' . $res;
		}
		if (count($application['resources']) == 0)
		{
			unset($application['dates']);
		}
		else
		{
			$resource_filters = array('active' => 1, 'rescategory_active' => 1, 'id' => $application['resources']);
			$_resources = $this->resource_bo->so->read(array('filters' => $resource_filters, 'sort' => 'sort', 'results' => -1));
			$_building_simple_booking = 0;
			foreach ($_resources['results'] as $_resource)
			{
				if ($_resource['simple_booking'] == 1)
				{
					$_building_simple_booking++;
				}
			}

			if ($_building_simple_booking == count($application['resources']))
			{
				$simple = true;
			}
		}
		$application['resource_ids'] = $resource_ids;

		$this->set_case_officer($application);

		//	$comments = array_reverse($application['comments']); //fixed in db
		$agegroups = $this->agegroup_bo->fetch_age_groups($top_level_activity, $include_inactive = true);
		//			_debug_array($application);
		//			_debug_array($agegroups);
		$agegroups = $agegroups['results'];
		$audience = $this->audience_bo->fetch_target_audience();
		$audience = $audience['results'];
		// Check if any bookings, allocations or events are associated with this application and related applications
		$application_ids_for_assoc = array($application['id']);
		if ($this->combine_applications && !empty($related_info['application_ids']))
		{
			$application_ids_for_assoc = $related_info['application_ids'];
		}

		$from = array();
		foreach ($application_ids_for_assoc as $app_id)
		{
			$associations = $this->assoc_bo->so->read(array(
				'filters' => array('application_id' => $app_id),
				'sort' => 'from_',
				'dir' => 'asc',
				'results' => 'all'
			));

			foreach ($associations['results'] as $assoc)
			{
				if (!in_array($assoc['from_'], $from))
				{
					$from[] = $assoc['from_'];
				}
			}
		}
		$num_associations = count($from);
		$from = array("data" => implode(',', $from));
		if ($this->is_assigned_to_current_user($application)) // || $this->acl->check('admin', Acl::ADD, 'booking'))
		{
			$application['currentuser'] = true;
		}
		else
		{
			$application['currentuser'] = false;
		}

		$collision_dates = array();
		// Check collisions for combined dates using their specific resources
		if (!empty($application['combined_dates']))
		{
			foreach ($application['combined_dates'] as &$date)
			{
				$collision = $this->bo->so->check_collision($date['resources'], $date['from_'], $date['to_']);
				if ($collision)
				{
					$collision_dates[] = $date['from_'];
				}
			}
		}
		$collision_dates = array("data" => implode(',', $collision_dates));
		// Parameters for combined dates are already generated above, no need to call check_date_availability
		$application['tabs'] = phpgwapi_jquery::tabview_generate($tabs, $active_tab);
		phpgwapi_jquery::formvalidator_generate(array('file'), 'file_form');
		self::rich_text_editor('comment');
		self::rich_text_editor('rejection_reason');
		self::rich_text_editor('acceptance_message');
		$application['description'] = html_entity_decode(nl2br($application['description']));
		$application['equipment'] = html_entity_decode(nl2br($application['equipment']));

		if (!empty($application['comments']))
		{
			foreach ($application['comments'] as  &$comments)
			{
				// Decode then purify: this feeds both the legacy XSL views
				// (disable-output-escaping="yes") and digdir/application.twig (|raw),
				// which render whatever is here as live HTML. Existing rows predate
				// write-side sanitisation (booking_uiapplication::add_comment) and may
				// still carry raw script/event-handler markup, and some rows are
				// double-encoded (decode resolves them; purify, run last, keeps them
				// from being revived after sanitisation).
				$comments['comment'] = Sanitizer::decode_then_purify(nl2br($comments['comment']));
			}
		}

		$location_id = $this->locations->get_id('booking', 'run');
		$custom_config = CreateObject('admin.soconfig', $location_id);
		$external_archive = !empty($custom_config->config_data['common_archive']['method']) ? $custom_config->config_data['common_archive']['method'] : '';

		if (Sanitizer::get_var('return_after_action', 'bool'))
		{
			$js = <<<JS
				$(document).ready(function ()
				{
					var return_after_action = document.getElementById("return_after_action");
					return_after_action.scrollIntoView();
				});
JS;
			phpgwapi_js::getInstance()->add_code('', $js);
		}

		$orgid = $this->organization_bo->so->get_orgid($application['customer_organization_number']);
		$organization = $this->organization_bo->read_single($orgid); // empty array if not found

		// Set page title - show combined view title if viewing multiple applications
		if ($this->combine_applications && !empty($application['related_application_count']) && $application['related_application_count'] > 1)
		{
			$this->flags['app_header'] = lang('combined_application') . ' (' . $application['related_application_count'] . ') - ' . $application['building_name'];
		}
		else
		{
			$this->flags['app_header'] = lang('application') . ' # ' . $application['id'] . ' - ' . $application['building_name'];
		}
		$this->flags['breadcrumb_selection'] = $this->flags['app_header'];
		Settings::getInstance()->update('flags', ['app_header' => $this->flags['app_header'], 'breadcrumb_selection' => $this->flags['breadcrumb_selection']]);
		$this->is_assigned_to($application);

		$internal_notes = CreateObject('phpgwapi.historylog', 'booking', '.application')->return_array(array(), array('C'), 'history_timestamp', 'ASC', $application['id']);
		foreach ($internal_notes as &$internal_note)
		{
			// Same raw-HTML sinks as $application['comments'] above
			// (bootstrap/application.xsl:1433 disable-output-escaping="yes",
			// digdir/application.twig:937 |raw) but this store's writer
			// (ApplicationRepository::addInternalNote) applies no sanitisation
			// at all on write, unlike add_comment().
			$internal_note['new_value'] = Sanitizer::decode_then_purify($internal_note['new_value']);
		}
		unset($internal_note);

		$application['resources_json'] = json_encode(array_map('intval', $application['resources']));

		self::add_javascript('booking', 'base', 'application.show.js');
		$config = CreateObject('phpgwapi.config', 'booking')->read();
		if (!empty($config['activate_application_articles']))
		{
			self::add_javascript('bookingfrontend', 'base', 'purchase_order_show.js');
		}
		phpgwapi_jquery::load_widget('select2');

		// Add related applications data for combined applications
		$related_applications = array();
		$show_edit_selection = false;
		if ($this->combine_applications)
		{
			$related_info = $this->bo->so->get_related_applications($application['id']);
			if ($related_info['total_count'] > 1)
			{
				$show_edit_selection = true;
				foreach ($related_info['application_ids'] as $app_id)
				{
					$related_app = $this->bo->read_single($app_id);
					if ($related_app)
					{
						$related_applications[] = array(
							'id' => $related_app['id'],
							'name' => $related_app['name'],
							'status' => $related_app['status'],
							'created' => pretty_timestamp($related_app['created']),
							'dates' => $this->format_application_dates($related_app),
							'resources' => $this->format_application_resources($related_app),
							'is_main' => ($app_id == $application['id'])
						);
					}
				}
			}
		}

		// Check if application has recurring data and prepare preview
		$recurring_data = null;
		$recurring_preview = array();
		$show_recurring_button = false;
		$recurring_allocation_url = '';
		$create_button_text = 'create_all_allocations';
		$create_button_count = 0;
		$has_conflicts = false;

		if (!empty($application['recurring_info']))
		{
			$show_recurring_button = true;

			// Parse recurring info
			$recurring_data = is_string($application['recurring_info'])
				? json_decode($application['recurring_info'], true)
				: $application['recurring_info'];

			// Generate preview of expected allocations first to check for conflicts
			if ($recurring_data && !empty($application['dates']))
			{
				$recurring_preview = $this->generate_recurring_preview($application, $recurring_data);
			}

			// Check if there are any conflicts in the preview
			$has_conflicts = false;
			$conflicts_count = 0;
			$non_conflict_count = 0;
			$existing_allocations_count = 0;

			if (!empty($recurring_preview))
			{
				foreach ($recurring_preview as $item)
				{
					// The create button is decided on ANY allocation on the date, active or
					// deactivated: the allocation wizard does not skip dates that already have
					// one. $item['exists'] only drives how the row is shown, so a conflict seen on
					// a date that has a deactivated allocation is ignored here ($has_conflicts too).
					if (!empty($item['has_any_allocation']))
					{
						$existing_allocations_count++;
					}
					else if (!empty($item['has_conflict']))
					{
						$has_conflicts = true;
						$conflicts_count++;
					}
					else
					{
						$non_conflict_count++;
					}
				}
			}

			// Create allocation URL
			$recurring_params = array(
				'menuaction' => 'booking.uiallocation.add',
				'recurring_application_id' => $application['id']
			);

			// Add skip_conflicts parameter when there are conflicts
			if ($has_conflicts)
			{
				$recurring_params['skip_conflicts'] = 1;
			}

			$recurring_allocation_url = self::link($recurring_params);

			// Determine button text based on conflict status
			$create_button_text = $has_conflicts ? 'create_non_conflicting_allocations' : 'create_all_allocations';
			$create_button_count = $has_conflicts ? $non_conflict_count : count($recurring_preview);

			// Disable button if there are no allocations to create OR if any allocations already exist
			// This prevents users from using "Create allocations" to edit existing allocations,
			// which would create inconsistent "shadow times" between admin and applicant views
			$can_create_allocations = $create_button_count > 0 && $existing_allocations_count == 0;

			// Determine if we have a mixed scenario (allocations exist but conflicts remain)
			$has_partial_allocations_with_conflicts = $existing_allocations_count > 0 && $conflicts_count > 0;
		}


		// Choose template based on whether application has recurring data
		$template_name = !empty($application['recurring_info']) ? 'application_recurring' : 'application';

		// Add season information for recurring template
		$season_info = null;
		if ($template_name === 'application_recurring' && !empty($application['dates']))
		{
			$season_bo = createObject('booking.boseason');
			$first_date = $application['dates'][0];
			$app_date = date('Y-m-d', strtotime($first_date['from_']));

			$seasons = $season_bo->read(array(
				'filters' => array(
					'active' => 1,
					'building_id' => $application['building_id'],
					'where' => array(
						"%%table%%.from_ <= '$app_date'",
						"%%table%%.to_ >= '$app_date'"
					)
				),
				'results' => 1
			));

			if (!empty($seasons['results'][0]))
			{
				$season = $seasons['results'][0];
				$season_info = array(
					'name' => $season['name'],
					'from_formatted' => date('d/m/Y', strtotime($season['from_'])),
					'to_formatted' => date('d/m/Y', strtotime($season['to_'])),
					'is_outseason' => !empty($recurring_data['outseason']),
					'has_custom_end' => !empty($recurring_data['repeat_until']),
					'end_reason' => ''
				);

				if (!empty($recurring_data['repeat_until']))
				{
					$season_info['end_reason'] = 'Slutter ' . $recurring_data['repeat_until'] . ' (før sesongslutt)';
				}
				elseif (!empty($recurring_data['outseason']))
				{
					$season_info['end_reason'] = 'Følger sesongslutt (' . $season_info['to_formatted'] . ')';
				}
				else
				{
					$season_info['end_reason'] = 'Begrenset periode (ikke til sesongslutt)';
				}
			}
		}
		//		_debug_array(array(
		//			'application'		 => $application,
		//			'organization'		 => $organization,
		//			'audience'			 => $audience,
		//			'agegroups'			 => $agegroups,
		//			'num_associations'	 => $num_associations,
		//			'assoc'				 => $from,
		//			'collision'			 => $collision_dates,
		//			'comments'			 => $comments,
		//			'simple'			 => $simple,
		//			'config'			 => $config,
		//			'export_pdf_action'	 => self::link(array('menuaction' => 'booking.uiapplication.export_pdf', 'id' => $application['id'])),
		//			'external_archive'	 => !empty($this->userSettings['preferences']['common']['archive_user_id']) ? $external_archive : '',
		//			'user_list'			 => array('options' => createObject('booking.sopermission_building')->get_user_list()),
		//			'internal_notes'	 => $internal_notes,
		//			'show_edit_selection' => $show_edit_selection,
		//			'related_applications' => $related_applications,
		//			'show_recurring_button' => $show_recurring_button,
		//			'recurring_allocation_url' => $recurring_allocation_url,
		//			'recurring_data' => $recurring_data,
		//			'recurring_preview' => $recurring_preview,
		//			'season_info' => $season_info,
		//			'create_button_text' => $create_button_text,
		//			'create_button_count' => $create_button_count,
		//			'has_conflicts' => $has_conflicts,
		//			'open_approve_modal' => $open_approve_modal,
		//			'show_recurring_summary' => $show_recurring_summary,
		//			'recurring_approval_summary' => $recurring_approval_summary
		//		));
		$template_data = array(
			'application'		 => $application,
			'organization'		 => $organization,
			'audience'			 => $audience,
			'agegroups'			 => $agegroups,
			'num_associations'	 => $num_associations,
			'assoc'				 => $from,
			'collision'			 => $collision_dates,
			'comments'			 => $comments,
			'simple'			 => $simple,
			'config'			 => $config,
			'export_pdf_action'	 => self::link(array('menuaction' => 'booking.uiapplication.export_pdf', 'id' => $application['id'])),
			'external_archive'	 => !empty($this->userSettings['preferences']['common']['archive_user_id']) ? $external_archive : '',
			'user_list'			 => array('options' => createObject('booking.sopermission_building')->get_user_list()),
			'internal_notes'	 => $internal_notes,
			'show_edit_selection' => $show_edit_selection,
			'related_applications' => $related_applications,
			'show_recurring_button' => $show_recurring_button,
			'recurring_allocation_url' => $recurring_allocation_url,
			'recurring_data' => $recurring_data,
			'recurring_preview' => $recurring_preview,
			'season_info' => $season_info,
			'create_button_text' => $create_button_text,
			'create_button_count' => $create_button_count,
			'has_conflicts' => $has_conflicts,
			'can_create_allocations' => $can_create_allocations,
			'has_partial_allocations_with_conflicts' => $has_partial_allocations_with_conflicts,
			'open_approve_modal' => $open_approve_modal,
			'show_recurring_summary' => $show_recurring_summary
		);

		self::render_template_xsl($template_name, $template_data);
	}

	private function generate_recurring_preview($application, $recurring_data)
	{
		$preview = array();

		if (empty($application['dates']) || empty($recurring_data))
		{
			return $preview;
		}

		// Get first date from application
		$first_date = $application['dates'][0];
		$from_time = new DateTime($first_date['from_']);
		$to_time = new DateTime($first_date['to_']);

		// Parse recurring settings - match allocation wizard logic
		$interval = isset($recurring_data['field_interval']) ? (int)$recurring_data['field_interval'] : 1;
		$repeat_until = null;
		// Whether the resolved bound is an INCLUSIVE end DATE that has to be advanced
		// by one whole day - see the comment above the bump further down. Every one of
		// the five branches that assigns $repeat_until sets this explicitly, including
		// the one that must NOT be bumped, so the decision is visible at the branch
		// rather than implied by this initialiser.
		$bound_is_inclusive = false;

		// Get season info like allocation wizard does
		$season_bo = createObject('booking.boseason');
		$app_date = $from_time->format('Y-m-d');

		// Find the specific season for this application using same logic as allocation wizard
		$seasons = $season_bo->read(array(
			'filters' => array(
				'active' => 1,
				'building_id' => $application['building_id'],
				'where' => array(
					"%%table%%.from_ <= '$app_date'",
					"%%table%%.to_ >= '$app_date'"
				)
			),
			'results' => 1
		));

		if (!empty($seasons['results'][0]))
		{
			$season = $seasons['results'][0];

			// If outseason is enabled, use season end date, otherwise use custom repeat_until
			if (!empty($recurring_data['outseason']))
			{
				// Use season end date when outseason is enabled
				// Season end - inclusive (allocation wizard: class.uiallocation.inc.php:789)
				$repeat_until = new DateTime($season['to_']);
				$bound_is_inclusive = true;
				$recurring_data['calculated_repeat_until'] = $repeat_until->format('d/m/Y');
			}
			else if (!empty($recurring_data['repeat_until']))
			{
				// Use custom repeat_until date when outseason is not enabled
				// The date the citizen picked - inclusive (allocation wizard: class.uiallocation.inc.php:783)
				$repeat_until = new DateTime($recurring_data['repeat_until']);
				$bound_is_inclusive = true;
			}
			else
			{
				// Fallback to season end if neither outseason nor repeat_until is set
				// Season end - inclusive. NOTE: the allocation wizard has no branch of
				// this shape at all; its recurrence block is gated on
				// (outseason || repeat_until) at class.uiallocation.inc.php:775, and this
				// branch is neither. It is bumped BY ANALOGY (season end <-> season end)
				// on a ruling, not because a measured wizard branch matches it.
				$repeat_until = new DateTime($season['to_']);
				$bound_is_inclusive = true;
				$recurring_data['calculated_repeat_until'] = $repeat_until->format('d/m/Y');
			}
		}
		else
		{
			// Fallback - use custom date or 3 months from first date
			if (!empty($recurring_data['repeat_until']))
			{
				// Same citizen-picked date as above, on the no-season path - inclusive
				// (allocation wizard: class.uiallocation.inc.php:783)
				$repeat_until = new DateTime($recurring_data['repeat_until']);
				$bound_is_inclusive = true;
			}
			else
			{
				$repeat_until = clone $from_time;
				$repeat_until->add(new DateInterval('P3M'));
				// NOT inclusive and NOT bumped - see the comment above the bump below.
				$bound_is_inclusive = false;
				$recurring_data['calculated_repeat_until'] = $repeat_until->format('d/m/Y');
			}
		}

		// Get existing allocations for this application
		$allocation_bo = createObject('booking.boallocation');
		$existing_allocations = $allocation_bo->read(array(
			'filters' => array('application_id' => $application['id']),
			'results' => -1
		));

		// Two views of the same rows. Only an ACTIVE allocation shows the date as created
		// (badge, Vis link). ANY allocation, active or deactivated, counts as the date
		// already having one: approval skips it and the create button is gated on it,
		// because Accept reactivates every allocation of the application.
		$existing_by_date = array();
		$any_allocation_by_date = array();
		if (!empty($existing_allocations['results']))
		{
			foreach ($existing_allocations['results'] as $alloc)
			{
				$key = date('Y-m-d H:i', strtotime($alloc['from_'])) . '_' . date('Y-m-d H:i', strtotime($alloc['to_']));
				$any_allocation_by_date[$key] = true;
				// A deactivated row is left out, so it can never replace the active one on a date
				if (!empty($alloc['active']))
				{
					$existing_by_date[$key] = $alloc;
				}
			}
		}

		// Build base allocation structure for validation (like allocation wizard)
		$base_allocation = array(
			'application_id' => $application['id'],
			'building_id' => $application['building_id'],
			'building_name' => $application['building_name'],
			'resources' => $application['resources'],
			'active' => '1',
			'completed' => '0',
			'skip_bas' => 0
		);

		// Add organization data if available, or find it by organization number
		if (!empty($application['customer_organization_id']))
		{
			$base_allocation['organization_id'] = $application['customer_organization_id'];
			$base_allocation['organization_name'] = $application['customer_organization_name'];
		}
		elseif (!empty($application['customer_organization_number']))
		{
			// Look up organization by number like allocation wizard does
			$organizations = createObject('booking.soorganization')->read(array(
				'results' => -1,
				'filters' => array(
					'organization_number' => $application['customer_organization_number'],
					'active' => 1
				)
			));
			if (!empty($organizations['results'][0]))
			{
				$base_allocation['organization_id'] = $organizations['results'][0]['id'];
				$base_allocation['organization_name'] = $organizations['results'][0]['name'];
			}
		}

		// Add cost field to satisfy validation (default to 0 like allocation wizard)
		$base_allocation['cost'] = '0';

		// Find and set season_id like allocation wizard does
		if (!empty($seasons['results'][0]))
		{
			$base_allocation['season_id'] = $seasons['results'][0]['id'];
			$base_allocation['season_name'] = $seasons['results'][0]['name'];
		}

		// Get resource names for display
		$resource_names = array();
		if (!empty($application['resources']))
		{
			$resource_bo = createObject('booking.boresource');
			$resources = $resource_bo->read(array(
				'filters' => array('id' => $application['resources']),
				'sort' => 'name',
				'results' => -1
			));
			if (!empty($resources['results']))
			{
				foreach ($resources['results'] as $resource)
				{
					$resource_names[] = $resource['name'];
				}
			}
		}
		$resource_display = implode(', ', $resource_names);

		// Generate preview dates using allocation wizard logic
		$max_dato = $to_time->getTimestamp(); // highest date from input (like allocation wizard)
		$interval_seconds = $interval * 60 * 60 * 24 * 7; // weeks in seconds (like allocation wizard)
		$repeat_until_timestamp = $repeat_until->getTimestamp();

		// An INCLUSIVE end DATE has to be advanced by one whole day. A citizen who picks
		// 29.04 means "and including 29.04", but a bare date parses to midnight at the
		// START of that day, and the loop below compares each occurrence's END datetime
		// against this bound - so an occurrence on the boundary date (13:00-14:00, say)
		// is strictly greater than its own day's midnight and gets dropped. The legacy
		// allocation wizard advances the bound for exactly this reason, and this bump
		// covers precisely the branches the wizard bumps:
		//   - the date the citizen picked, season found     (class.uiallocation.inc.php:783)
		//   - the same date on the no-season path           (class.uiallocation.inc.php:783)
		//   - the season end via outseason                  (class.uiallocation.inc.php:789)
		//   - the season end fallback                       (class.uiallocation.inc.php:789
		//     BY ANALOGY ONLY - the wizard's block is gated on (outseason || repeat_until)
		//     at :775 and cannot express this branch, so there is no measured wizard
		//     behaviour behind this one cell; see the note at the branch itself)
		// all `+ 60 * 60 * 24` there, which is why the wizard lists 5 occurrences where
		// this page listed 4 on identical input.
		//
		// The `+3 months` fallback is DELIBERATELY EXCLUDED. It is not a date anyone
		// picked and the wizard has no such branch at all. The premise above does not
		// hold there either: that bound is `clone $from_time` plus P3M, so it carries the
		// start TIME (13:00), not midnight, and there is nothing to advance past. Bumping
		// it grows the series by an occurrence no other copy produces - 14 where both the
		// wizard and services/ApplicationService.php give 13, measured on a weekly series
		// from 2027-04-01 13:00.
		//
		// Raw seconds rather than DateInterval('P1D') on purpose: the wizard
		// (class.uiallocation.inc.php:783/:789) and services/ApplicationService.php:646
		// both add `60 * 60 * 24`, and a calendar-aware +1 day would diverge from both
		// across a DST transition - the one place these three copies must not differ.
		// Applied to the timestamp rather than to $repeat_until itself so the bump
		// cannot leak into anything else derived from that object. Today nothing is:
		// $recurring_data arrives BY VALUE and the 'calculated_repeat_until' the
		// template renders is the caller's own copy (see :4844), so the assignments in
		// the branches above are dead. Keep it that way - making the parameter a
		// reference, or returning it, would put a display date one day past the one the
		// citizen picked if the bump were applied to the object instead.
		if ($bound_is_inclusive)
		{
			$repeat_until_timestamp += 60 * 60 * 24;
		}

		$i = 0;
		$max_iterations = 50; // Safety limit

		// Use allocation wizard's exact loop condition and date calculation
		while (($max_dato + ($interval_seconds * $i)) <= $repeat_until_timestamp && $i < $max_iterations)
		{
			// Calculate dates using allocation wizard method
			$fromdate = date('Y-m-d H:i', $from_time->getTimestamp() + ($interval_seconds * $i));
			$todate = date('Y-m-d H:i', $to_time->getTimestamp() + ($interval_seconds * $i));

			$current_from = new DateTime($fromdate);
			$current_to = new DateTime($todate);

			// Use Norwegian date formatting like other parts of the system
			$date_formatted = pretty_timestamp($fromdate);
			$weekday_no = date('w', $current_from->getTimestamp());
			$weekdays_no = array('søndag', 'mandag', 'tirsdag', 'onsdag', 'torsdag', 'fredag', 'lørdag');
			$months_no = array('', 'januar', 'februar', 'mars', 'april', 'mai', 'juni', 'juli', 'august', 'september', 'oktober', 'november', 'desember');

			$day_no = $weekdays_no[$weekday_no];
			$month_no = $months_no[(int)$current_from->format('n')];
			$date_display_no = ucfirst($day_no) . ' ' . $current_from->format('j') . '. ' . $month_no . ' ' . $current_from->format('Y');

			$preview_item = array(
				'from' => $fromdate,
				'to' => $todate,
				'from_formatted' => $current_from->format('d/m/Y H:i'),
				'to_formatted' => $current_to->format('H:i'),
				'date_display' => $date_display_no,
				'time_display' => $current_from->format('H:i') . ' - ' . $current_to->format('H:i'),
				'resource_display' => $resource_display,
				'exists' => false,
				'has_any_allocation' => false,
				'allocation_id' => null,
				'allocation_link' => null,
				'has_conflict' => false,
				'conflict_errors' => null
			);

			// Check if allocation exists for this date/time
			$key = $fromdate . '_' . $todate;
			$preview_item['has_any_allocation'] = isset($any_allocation_by_date[$key]);
			if (isset($existing_by_date[$key]))
			{
				$preview_item['exists'] = true;
				$preview_item['allocation_id'] = $existing_by_date[$key]['id'];
				$preview_item['allocation_link'] = self::link(array('menuaction' => 'booking.uiallocation.show', 'id' => $existing_by_date[$key]['id']));
			}
			else
			{
				// Use direct collision checking like application show page does
				$collision = $this->bo->so->check_collision($application['resources'], $fromdate, $todate);

				if ($collision)
				{
					$preview_item['has_conflict'] = true;

					// Get detailed conflict information
					$conflicts = $this->get_conflict_details($application['resources'], $fromdate, $todate);
					$conflict_details = array();
					$conflict_links = array();

					foreach ($conflicts as $conflict)
					{
						$conflict_name = $conflict['name'];
						$conflict_details[] = $conflict_name;
						$conflict_links['item_' . count($conflict_links)] = array(
							'name' => $conflict_name,
							'link' => $conflict['link'],
							'type' => $conflict['type']
						);
					}

					$preview_item['conflict_details'] = implode(', ', $conflict_details);
					$preview_item['conflict_links'] = $conflict_links;
					$preview_item['conflict_count'] = count($conflicts);

					// Debug: Force show some test data for debugging
					if (empty($conflicts))
					{
						$preview_item['conflict_details'] = lang('conflict_unknown_detected');
						$preview_item['conflict_links'] = array(
							'unknown_item' => array(
								'name' => lang('conflict_unknown_check_schedule'),
								'link' => self::link(array(
									'menuaction' => 'booking.uibuilding.schedule',
									'id' => $application['building_id'],
									'date' => $current_from->format('d.m.Y'),
									'filter_resource' => implode(',', $application['resources'])
								)),
								'type' => 'unknown'
							)
						);
					}

					// Create link to schedule view for this time slot
					$schedule_params = array(
						'menuaction' => 'booking.uibuilding.schedule',
						'id' => $application['building_id'],
						'date' => $current_from->format('d.m.Y'),
						'filter_resource' => implode(',', $application['resources'])
					);
					$preview_item['schedule_link'] = self::link($schedule_params);
				}
			}

			$preview["item_$i"] = $preview_item;

			// Move to next iteration (like allocation wizard)
			$i++;
		}

		return $preview;
	}

	function get_activity_data()
	{
		$activity_id = Sanitizer::get_var('activity_id', 'int', 'REQUEST', -1);
		$activity_path = $this->activity_bo->get_path($activity_id);
		$top_level_activity = $activity_path ? $activity_path[0]['id'] : -1;
		$agegroups = $this->agegroup_bo->fetch_age_groups($top_level_activity);
		$audience = $this->audience_bo->fetch_target_audience($top_level_activity);
		return array(
			'agegroups' => $agegroups['results'],
			'audience' => $audience['results'],
		);
	}


	// Returns a list of basic data for the partial applications for the current session ID
	function get_partials()
	{
		$ret		 = array();
		$list		 = array();
		$session_id	 = $this->sessions->get_session_id();
		if (!empty($session_id))
		{
			$partials = $this->bo->get_partials_list($session_id);
			foreach ($partials['results'] as $partial)
			{
				$item					 = array('orders' => $partial['orders']);
				$item['id']				 = $partial['id'];
				$item['building_name']	 = $partial['building_name'];
				$item['dates']			 = $partial['dates'];
				$resources				 = $this->resource_bo->so->read(array(
					'sort'		 => 'sort',
					'results'	 => 'all',
					'filters'	 => array('id' => $partial['resources']),
					'results'	 => 'all'
				));
				foreach ($resources['results'] as $resource)
				{
					$res				 = array(
						'id'	 => $resource['id'],
						'name'	 => $resource['name'],
					);
					$item['resources'][] = $res;
				}
				$list[] = $item;
			}

			$ret = array(
				'list'		 => $list,
				'total_sum'	 => $partials['total_sum'],
			);
		}
		return $ret;
	}

	function delete_partial($id = 0)
	{
		$status = array('deleted' => false);
		if (!$id)
		{
			$id = Sanitizer::get_var('id', 'int', 'POST');
		}
		$session_id = $this->sessions->get_session_id();
		if (!empty($session_id) && $id > 0)
		{
			$partials = $this->get_partials($session_id);

			Db::getInstance()->transaction_begin();

			$bo_block = createObject('booking.boblock');

			$exists = false;
			foreach ($partials['list'] as $partial)
			{
				if ($partial['id'] == $id)
				{
					$bo_block->cancel_block($session_id, $partial['dates'], $partial['resources']);
					$exists = true;
					break;
				}
			}
			if ($exists)
			{
				$application_id = $id;
				createObject('booking.sopurchase_order')->delete_purchase_order($application_id);
				$this->bo->delete_application($id);
				$status['deleted'] = true;
			}

			Db::getInstance()->transaction_commit();
		}
		return $status;
	}

	function delete()
	{
		if (!$this->acl_delete)
		{
			return lang('sorry - insufficient rights');
		}

		$application_id = Sanitizer::get_var('id', 'int', 'GET');

		$soassociation = new booking_soapplication_association();
		$associations = $soassociation->read(array('results' => -1, 'filters' => array('application_id' => $application_id)));

		if (empty($associations['total_records']) && $application_id)
		{
			Db::getInstance()->transaction_begin();
			createObject('booking.sopurchase_order')->delete_purchase_order($application_id);
			$this->bo->delete_application($application_id);
			$status = lang('deleted');
			Db::getInstance()->transaction_commit();
		}
		else
		{
			$status = lang('error');
		}
		return $status;
	}

	function archive_as_rejected()
	{
		if (!$this->acl_edit)
		{
			return lang('sorry - insufficient rights');
		}

		$application_id = Sanitizer::get_var('id', 'int', 'GET');

		if ($application_id)
		{
			Db::getInstance()->transaction_begin();

			$application = $this->bo->read_single($application_id);
			if ($application['status'] !== 'REJECTED')
			{
				$comment = lang('Application archived as rejected');
				createObject('booking.sopurchase_order')->delete_purchase_order($application_id);

				//find related items and set them to inactive
				$soassociation = new booking_soapplication_association();
				$associations = $soassociation->read(array('results' => -1, 'filters' => array('application_id' => $application_id)));
				foreach ($associations['results'] as $association)
				{
					if ($association['active'] === 1)
					{
						$association_object = createObject('booking.so' . $association['type']);
						$association_item = $association_object->read_single($association['id']);
						if ($association['type'] === 'event')
						{
							$this->add_comment($association_item, $comment);
						}
						$association_item['active'] = 0;
						$association_object->update($association_item);
					}
				}

				$application['status'] = 'REJECTED';
				// add a comment to the application history log

				$this->add_comment($application, $comment);
				$this->bo->so->update($application);
				$status = lang('%1 archived as rejected', $application_id);
			}
			else
			{
				$status = lang('%1 already rejected', $application_id);
			}

			Db::getInstance()->transaction_commit();
		}
		else
		{
			$status = lang('error');
		}
		return $status;
	}

	function archive_as_accepted()
	{
		if (!$this->acl_edit)
		{
			return lang('sorry - insufficient rights');
		}

		$application_id = Sanitizer::get_var('id', 'int', 'GET');

		if ($application_id)
		{

			$application = $this->bo->read_single($application_id);
			if ($application['status'] !== 'ACCEPTED')
			{
				$comment = lang('Application archived as accepted');
				$application['status'] = 'ACCEPTED';
				// add a comment to the application history log
				$this->add_comment($application, $comment);
				$this->bo->so->update($application);
				$status = lang('%1 archived as accepted', $application_id);
			}
			else
			{
				$status = lang('%1 already accepted', $application_id);
			}
		}
		else
		{
			$status = lang('error');
		}
		return $status;
	}

	function get_event_cost(&$event)
	{
		$filters		 = array('id' => $event['application_id']);
		$params			 = array('filters' => $filters, 'results' => 'all');

		$applications	 = $this->bo->so->read($params);

		$this->bo->so->get_purchase_order($applications);

		$event['cost'] = 0;
		foreach ($applications['results'] as $application)
		{
			foreach ($application['orders'] as $order)
			{
				if (empty($order['paid']))
				{
					$event['cost'] += (float)$order['sum'];
				}
			}
		}
	}

	private function add_payment(array $application_ids)
	{
		$soapplication	 = CreateObject('booking.soapplication');
		$filters		 = array('id' => $application_ids);
		$params			 = array('filters' => $filters, 'results' => 'all');
		$applications	 = $soapplication->read($params);

		$soapplication->get_purchase_order($applications);

		foreach ($applications['results'] as $application)
		{
			foreach ($application['orders'] as $order)
			{
				if (empty($order['paid']))
				{
					$soapplication->add_payment($order['order_id'], 'local_invoice', 'live', 2);
				}
			}
		}
	}

	private function add_internal_note($id, $internal_note_content)
	{
		$historylog	= CreateObject('phpgwapi.historylog', 'booking', '.application');
		return $historylog->add('C', $id, $internal_note_content);
	}


	private function format_application_dates($application)
	{
		if (empty($application['dates']))
		{
			return '';
		}

		$date_strings = array();
		foreach ($application['dates'] as $date)
		{
			$date_strings[] = pretty_timestamp($date['from_']) . ' - ' . pretty_timestamp($date['to_']);
		}
		return implode(', ', $date_strings);
	}

	private function format_application_resources($application)
	{
		if (empty($application['resources']))
		{
			return '';
		}

		$resource_names = array();
		foreach ($application['resources'] as $resource)
		{
			$resource_names[] = $resource['name'];
		}
		return implode(', ', $resource_names);
	}

	/**
	 * Send group notification for combined applications using modern EmailService
	 */
	private function sendGroupNotification($application_ids, $primary_application)
	{
		try
		{
			// The case officer's comment is a runtime property (not a DB column).
			// Prefer the explicit acceptance/rejection message from POST over whatever
			// ended up on the primary application, because auto-rejection can overwrite
			// the user's comment before we get here.
			$comment = Sanitizer::get_var('acceptance_message', 'html', 'POST')
				?: Sanitizer::get_var('rejection_reason', 'html', 'POST')
				?: Sanitizer::get_var('comment', 'html', 'POST')
				?: ($primary_application['comment'] ?? null);

			// Load all related applications
			$applications = [];
			foreach ($application_ids as $app_id)
			{
				$app = $this->bo->read_single($app_id);
				if ($app)
				{
					// Keep the actual status from database (don't override)
					// Each application may have different status (ACCEPTED, REJECTED, etc.)
					if ($comment)
					{
						$app['comment'] = $comment;
					}
					$applications[] = $app;
				}
			}

			if (empty($applications))
			{
				return '';
			}

			// Use modern EmailService for group notification
			$emailService = new EmailService();
			$created = false; // These are status updates, not new applications
			$success = $emailService->sendApplicationGroupNotification($applications, $created);

			// Return the contact email for logging purposes
			return $success ? $applications[0]['contact_email'] : '';
		}
		catch (Exception $e)
		{
			Cache::message_set("Group notification failed: " . $e->getMessage(), 'error');
			return '';
		}
	}

	/**
	 * Get detailed information about conflicting bookings/events/blocks for a time slot
	 * Uses the new get_collision_details method for exact results
	 */
	private function get_conflict_details($resources, $from_, $to_)
	{
		$conflicts = array();

		if (empty($resources) || !is_array($resources))
		{
			return $conflicts;
		}

		// Use the new method that returns exact collision details
		$collision_details = $this->bo->so->get_collision_details($resources, $from_, $to_);

		foreach ($collision_details as $collision)
		{
			$time_display = date('H:i', strtotime($collision['from_'])) . ' - ' . date('H:i', strtotime($collision['to_']));
			$name = $collision['name'];

			// Add specific naming based on type
			if ($collision['type'] == 'block')
			{
				$name = lang('conflict_block') . ' #' . $collision['id'];
			}
			elseif ($collision['type'] == 'allocation')
			{
				// Name is already formatted as "Tildeling (Org Name)" from SQL
				$name = $collision['name'];
			}
			elseif ($collision['type'] == 'event')
			{
				$name = ($collision['name'] == lang('conflict_event')) ? lang('conflict_event') . ' #' . $collision['id'] : $collision['name'];
			}

			// Create appropriate link based on type
			$link = '';
			switch ($collision['type'])
			{
				case 'block':
					$link = self::link(array('menuaction' => 'booking.uiblock.show', 'id' => $collision['id']));
					break;
				case 'allocation':
					$link = self::link(array('menuaction' => 'booking.uiallocation.show', 'id' => $collision['id']));
					break;
				case 'event':
					$link = self::link(array('menuaction' => 'booking.uievent.edit', 'id' => $collision['id']));
					break;
			}

			$conflicts[] = array(
				'id' => $collision['id'],
				'type' => $collision['type'],
				'name' => $name . ' (' . $time_display . ')',
				'link' => $link
			);
		}

		return $conflicts;
	}

	/**
	 * Create recurring allocations when an application is approved
	 * Returns a summary of created and failed allocations
	 */
	private function create_recurring_allocations_on_approval($application)
	{
		$summary = array(
			'created' => array(),
			'failed' => array(),
			'total_attempted' => 0
		);

		if (empty($application['recurring_info']))
		{
			return $summary;
		}

		// Parse recurring info
		$recurring_data = is_string($application['recurring_info'])
			? json_decode($application['recurring_info'], true)
			: $application['recurring_info'];

		if (!$recurring_data || empty($application['dates']))
		{
			return $summary;
		}

		// Generate the recurring preview to know what to create
		$recurring_preview = $this->generate_recurring_preview($application, $recurring_data);
		$summary['total_attempted'] = count($recurring_preview);

		// Create allocation BO to handle the creation
		$allocation_bo = createObject('booking.boallocation');

		// One recurrence group for the whole application, resolved before the loop.
		// The loop below skips occurrences that already exist, so a second approval
		// run creates only the gaps - it has to join the group the first run made
		// rather than mint a second one and split the series.
		$allocation_group_id = $allocation_bo->so->find_or_mint_application_group_id($application['id']);

		// Get resource names for display
		$resource_names = array();
		if (!empty($application['resources']))
		{
			$resource_bo = createObject('booking.boresource');
			$resources = $resource_bo->read(array(
				'filters' => array('id' => $application['resources']),
				'sort' => 'name',
				'results' => -1
			));
			if (!empty($resources['results']))
			{
				foreach ($resources['results'] as $resource)
				{
					$resource_names[] = $resource['name'];
				}
			}
		}
		$resource_display = implode(', ', $resource_names);

		// Try to create each allocation
		foreach ($recurring_preview as $preview_item)
		{
			// Skip if the date already has an allocation, active or deactivated. Accept
			// reactivates the deactivated one, so creating a new row would book the date
			// twice. This has to stay BEFORE the conflict check below: a date with only a
			// deactivated allocation can show as a conflict, and must not be listed as failed.
			if ($preview_item['has_any_allocation'])
			{
				continue;
			}

			// Skip if there are conflicts
			if ($preview_item['has_conflict'])
			{
				$summary['failed'][] = array(
					'date' => $preview_item['date_display'],
					'time' => $preview_item['time_display'],
					'resources' => $resource_display,
					'reason' => 'Konflikt',
					'from' => $preview_item['from'],
					'to' => $preview_item['to']
				);
				continue;
			}

			// Resolve organization_id - required field
			$org_id = null;
			if (!empty($application['customer_organization_id']))
			{
				$org_id = $application['customer_organization_id'];
			}
			elseif (!empty($application['customer_organization_number']))
			{
				$organizations = createObject('booking.soorganization')->read(array(
					'results' => -1,
					'filters' => array(
						'organization_number' => $application['customer_organization_number'],
						'active' => 1
					)
				));
				if (!empty($organizations['results'][0]))
				{
					$org_id = $organizations['results'][0]['id'];
				}
			}

			if (empty($org_id))
			{
				$summary['failed'][] = array(
					'date' => $preview_item['date_display'],
					'time' => $preview_item['time_display'],
					'resources' => $resource_display,
					'reason' => lang('missing_organization'),
					'from' => $preview_item['from'],
					'to' => $preview_item['to']
				);
				continue;
			}

			// Build allocation data
			$allocation = array(
				'application_id' => $application['id'],
				'building_id' => $application['building_id'],
				'resources' => $application['resources'],
				'from_' => $preview_item['from'],
				'to_' => $preview_item['to'],
				'active' => '1',
				'completed' => '0',
				'cost' => '0',
				'organization_id' => $org_id,
				'skip_bas' => 0,
				'allocation_group_id' => $allocation_group_id
			);

			// Add season info - required for allocation creation
			$season_bo = createObject('booking.boseason');
			$app_date = date('Y-m-d', strtotime($preview_item['from']));
			$seasons = $season_bo->read(array(
				'filters' => array(
					'active' => 1,
					'building_id' => $application['building_id'],
					'where' => array(
						"%%table%%.from_ <= '$app_date'",
						"%%table%%.to_ >= '$app_date'"
					)
				),
				'results' => 1
			));

			if (!empty($seasons['results'][0]))
			{
				$allocation['season_id'] = $seasons['results'][0]['id'];
			}
			else
			{
				// No active season covers this date - skip allocation
				$summary['failed'][] = array(
					'date' => $preview_item['date_display'],
					'time' => $preview_item['time_display'],
					'resources' => $resource_display,
					'reason' => lang('no_active_season_found_for_this_date'),
					'from' => $preview_item['from'],
					'to' => $preview_item['to']
				);
				continue;
			}

			// Try to create the allocation
			try
			{
				$receipt = $allocation_bo->add($allocation);
				if ($receipt && !empty($receipt['id']))
				{
					$summary['created'][] = array(
						'id' => $receipt['id'],
						'date' => $preview_item['date_display'],
						'time' => $preview_item['time_display'],
						'resources' => $resource_display,
						'from' => $preview_item['from'],
						'to' => $preview_item['to']
					);
				}
				else
				{
					$summary['failed'][] = array(
						'date' => $preview_item['date_display'],
						'time' => $preview_item['time_display'],
						'resources' => $resource_display,
						'reason' => 'Ukjent feil ved opprettelse',
						'from' => $preview_item['from'],
						'to' => $preview_item['to']
					);
				}
			}
			catch (Exception $e)
			{
				$summary['failed'][] = array(
					'date' => $preview_item['date_display'],
					'time' => $preview_item['time_display'],
					'resources' => $resource_display,
					'reason' => $e->getMessage(),
					'from' => $preview_item['from'],
					'to' => $preview_item['to']
				);
			}
		}

		return $summary;
	}
}
