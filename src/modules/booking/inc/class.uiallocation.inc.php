<?php

	use App\modules\phpgwapi\services\Settings;
	use App\modules\phpgwapi\services\Cache;

	phpgw::import_class('booking.uicommon');
	phpgw::import_class('booking.boorganization');

	phpgw::import_class('booking.uidocument_building');
	phpgw::import_class('booking.uipermission_building');

//	phpgw::import_class('phpgwapi.uicommon_jquery');

	class booking_uiallocation extends booking_uicommon
	{

		public $public_functions = array
			(
			'index' => true,
			'query' => true,
			'add' => true,
			'show' => true,
			'edit' => true,
			'delete' => true,
			'info' => true,
			'toggle_show_inactive' => true,
			'cascade_preview' => true,
		);
		protected
			$organization_bo, $building_bo, $season_bo, $resource_bo, $sopurchase_order, $fields, $display_name,$export_filters;
		public function __construct()
		{
			parent::__construct();
			$this->bo = CreateObject('booking.boallocation');
			$this->organization_bo = CreateObject('booking.boorganization');
			$this->building_bo = CreateObject('booking.bobuilding');
			$this->season_bo = CreateObject('booking.boseason');
			$this->resource_bo = CreateObject('booking.boresource');
			$this->sopurchase_order = createObject('booking.sopurchase_order');
			self::set_active_menu('booking::applications::allocations');
			$this->fields = array('resources', 'cost', 'application_id',
				'building_id', 'building_name',
				'season_id', 'season_name',
				'organization_id', 'organization_name',
				'organization_shortname', 'from_', 'to_', 'active', 'skip_bas',
			'additional_invoice_information');

			$this->display_name = lang('allocations');
			Settings::getInstance()->update('flags', ['app_header' => lang('booking') . "::{$this->display_name}"]);
		}

		public function index()
		{
			if (Sanitizer::get_var('phpgw_return_as') == 'json')
			{
				return $this->query();
			}
			self::add_javascript('booking', 'base', 'allocation_list.js');

			phpgwapi_jquery::load_widget('menu');
			phpgwapi_jquery::load_widget('autocomplete');
			$build_id = Sanitizer::get_var('buildings', 'int', 'REQUEST', null);
			$data = array(
				'datatable_name' => $this->display_name,
				'form' => array(
					'toolbar' => array(
						'item' => array(
							array('type' => 'autocomplete',
								'name' => 'building',
								'ui' => 'building',
								'text' => lang('Building') . ':',
								'onItemSelect' => 'updateBuildingFilter',
								'onClearSelection' => 'clearBuildingFilter'
							),
							array('type' => 'autocomplete',
								'name' => 'season',
								'ui' => 'season',
								'text' => lang('Season') . ':',
								'depends' => 'building',
								'requestGenerator' => 'requestWithBuildingFilter',
							),
							array('type' => 'filter',
								'name' => 'organizations',
								'text' => lang('Organization') . ':',
								'list' => $this->bo->so->get_organizations(),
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
					'source' => self::link(array('menuaction' => 'booking.uiallocation.index', 'phpgw_return_as' => 'json')),
					'sorted_by' => array('key' => 0, 'dir' => 'desc'), //id
					'field' => array(
						array(
							'key' => 'id',
							'label' => lang('ID'),
							'formatter' => 'JqueryPortico.formatLink'
						),
						array(
							'key' => 'organization_name',
							'label' => lang('Organization'),
						),
						array(
							'key' => 'organization_shortname',
							'label' => lang('Organization shortname')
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
							'key' => 'season_name',
							'label' => lang('Season')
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
							'key' => 'cost',
							'label' => lang('cost')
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


			if ($this->bo->allow_create())
			{
				$data['datatable']['new_item'] = self::link(array('menuaction' => 'booking.uiallocation.add'));
			}

			$data['datatable']['actions'][] = array(
				'my_name'	 => 'toggle_inactive',
				'className'	 => 'save',
				'type'		 => 'custom',
				'statustext' => $_SESSION['showall'] ? lang('Show only active') : lang('Show all'),
				'text'		 => $_SESSION['showall'] ? lang('Show only active') : lang('Show all'),
				'custom_code'	 => 'window.open("' .self::link(array('menuaction' => $this->url_prefix . '.toggle_show_inactive')) . '", "_self");',
			);

			$data['filters'] = $this->export_filters;
			self::render_template_xsl('datatable2', $data);
		}

		public function query()
		{
			if (isset($_SESSION['showall']))
			{
				unset($filters['building_name']);
				unset($filters['organization_id']);
				unset($filters['season_id']);
			}
			else
			{
				$testdata = Sanitizer::get_var('filter_building_id', 'int', 'REQUEST', null);
				if ($testdata != 0)
				{
					$filters['building_name'] = $this->bo->so->get_building(Sanitizer::get_var('filter_building_id', 'int', 'REQUEST', null));
				}
				else
				{
					unset($filters['building_name']);
				}
				$testdata2 = Sanitizer::get_var('organizations', 'int', 'REQUEST', null);
				if ($testdata2 != 0)
				{
					$filters['organization_id'] = $this->bo->so->get_organization(Sanitizer::get_var('organizations', 'int', 'REQUEST', null));
				}
				else
				{
					unset($filters['organization_id']);
				}
				$testdata3 = Sanitizer::get_var('filter_season_id', 'int', 'REQUEST', null);
				if ($testdata3 != 0)
				{
					$filters['season_id'] = $this->bo->so->get_season(Sanitizer::get_var('filter_season_id', 'int', 'REQUEST', null));
				}
				else
				{
					unset($filters['season_id']);
				}
			}

			$search = Sanitizer::get_var('search');
			$order = Sanitizer::get_var('order');
			$columns = Sanitizer::get_var('columns');

			$params = array(
				'start' => Sanitizer::get_var('start', 'int', 'REQUEST', 0),
				'results' => Sanitizer::get_var('length', 'int', 'REQUEST', 0),
				'query' => $search['value'],
				'order' => $columns[$order[0]['column']]['data'],
				'sort' => $columns[$order[0]['column']]['data'],
				'dir' => $order[0]['dir'],
				'filters' => $filters,
			);

			$allocations = $this->bo->so->read($params);
			array_walk($allocations["results"], array($this, "_add_links"), "booking.uiallocation.show");

			foreach ($allocations['results'] as &$allocation)
			{
				$allocation['from_'] = pretty_timestamp($allocation['from_']);
				$allocation['to_'] = pretty_timestamp($allocation['to_']);
				$allocation['cost_history'] = count($this->bo->so->get_ordered_costs($allocation['id']));
				$resources = $this->resource_bo->so->read(array(
								'sort'    => 'sort',
								'results' =>'all',
								'filters' => array('id' => $allocation['resources']), 'results' =>'all'
					));
				$resource_names = array();
				if($resources['results'])
				{
					foreach ($resources['results'] as $resource)
					{
						$resource_names[] = $resource['name'];
					}
				}
				$allocation['resource_names'] = implode(', ', $resource_names);
			}

			return $this->jquery_results($allocations);
		}

		public function index_json()
		{
			if (isset($_SESSION['showall']))
			{
				unset($filters['building_name']);
				unset($filters['organization_id']);
				unset($filters['season_id']);
			}
			else
			{
				$testdata = Sanitizer::get_var('filter_building_id', 'int', 'REQUEST', null);
				if ($testdata != 0)
				{
					$filters['building_name'] = $this->bo->so->get_building(Sanitizer::get_var('filter_building_id', 'int', 'REQUEST', null));
				}
				else
				{
					unset($filters['building_name']);
				}
				$testdata2 = Sanitizer::get_var('organizations', 'int', 'REQUEST', null);
				if ($testdata2 != 0)
				{
					$filters['organization_id'] = $this->bo->so->get_organization(Sanitizer::get_var('organizations', 'int', 'REQUEST', null));
				}
				else
				{
					unset($filters['organization_id']);
				}
				$testdata3 = Sanitizer::get_var('filter_season_id', 'int', 'REQUEST', null);
				if ($testdata3 != 0)
				{
					$filters['season_id'] = $this->bo->so->get_season(Sanitizer::get_var('filter_season_id', 'int', 'REQUEST', null));
				}
				else
				{
					unset($filters['season_id']);
				}
			}

			$params = array(
				'start' => Sanitizer::get_var('startIndex', 'int', 'REQUEST', 0),
				'results' => Sanitizer::get_var('results', 'int', 'REQUEST', null),
				'query' => Sanitizer::get_var('query'),
				'sort' => Sanitizer::get_var('sort'),
				'dir' => Sanitizer::get_var('dir'),
				'filters' => $filters
			);

			$allocations = $this->bo->so->read($params);
			array_walk($allocations["results"], array($this, "_add_links"), "booking.uiallocation.show");

			foreach ($allocations['results'] as &$allocation)
			{
				$allocation['from_'] = pretty_timestamp($allocation['from_']);
				$allocation['to_'] = pretty_timestamp($allocation['to_']);
			}

			return $this->yui_results($allocations);
		}

		protected function add_cost_history( &$allocation, $comment = '', $cost = '0.00' )
		{
			if (!$comment)
			{
				$comment = lang('cost is set');
			}

			$allocation['costs'][] = array(
				'time' => 'now',
				'author' => $this->current_account_fullname(),
				'comment' => $comment,
				'cost' => (float)$cost
			);
		}

		/**
		 * Carry a price the officer set on one allocation across to the rest of its
		 * recurrence group.
		 *
		 * $from_ narrows the reach to the occurrences starting at or after that
		 * time - the "Oppdater fremtidige" scope. Null reaches the whole group.
		 *
		 * $overwrite_locked is the "Overskriv alle" answer to the second dialog.
		 * False - the default, and what "Behold de manuelle" posts - leaves the
		 * members whose price was set individually completely alone: no cost
		 * change, no history row, and their mark untouched.
		 *
		 * The two populations are written by two different mechanisms on purpose:
		 *
		 *  - unlocked members go through bo->update(), which is what keeps the
		 *    three things a bare write drops: the cost history row, the webhook
		 *    notification, and the cost on the un-exported bb_completed_reservation
		 *    row. This path is byte-for-byte the same under both buttons, so
		 *    choosing to overwrite never changes what happens to the rest;
		 *  - locked members go through so->update_price_only(), a statement naming
		 *    only cost and price_locked. These are rows the officer never opened in
		 *    a form, and a writer that cannot name a date cannot move one.
		 *
		 * The webhook is the one side effect the override does not carry. It
		 * announces "an allocation changed" to external subscribers and is fired
		 * inside a try/catch that swallows its own failures, so it is advisory, not
		 * part of the record - unlike the history row and the invoice cost, which
		 * are. Naming it here so the omission is a decision and not an oversight.
		 *
		 * THE PRICE MOVES AS PURCHASE-ORDER LINES, NOT AS A NUMBER.
		 *
		 * With activate_application_articles on, bb_allocation.cost is not what the
		 * system reads: the edit page below renders the price from the purchase
		 * order and leaves cost readOnly, and async_task_update_reservation_state
		 * invoices the order and then writes the order's sum back over cost. A
		 * cascade that moved cost alone was therefore invisible on the page,
		 * unbilled, and reverted the moment the occurrence expired - it looked like
		 * a cascade that had not run, and it was measured as one.
		 *
		 * So each member's own order is rewritten from the source's lines first,
		 * and its cost is then taken from what that order TOTALS, which
		 * get_single_purchase_order() reports tax-inclusive. Nothing here computes
		 * a price; it copies one and reads the receipt.
		 *
		 * Two members can come back untouched, and both must also keep their cost:
		 * one whose order has been billed, and one whose completed reservation has
		 * already been exported. Writing a cost onto a member whose order stayed
		 * stale would re-create the exact split this method exists to close, so a
		 * skip is a skip of the whole member. The officer is told which.
		 *
		 * With articles off - or with a source that has no lines to copy - none of
		 * this applies: cost IS the price there, and the cascade behaves as it did
		 * before, writing the number and nothing else.
		 *
		 * @return array the ids that were moved
		 */
		protected function cascade_group_price( $allocation_group_id, $source_id, $cost, $from_ = null, $overwrite_locked = false, $application_id = 0, $articles_active = false )
		{
			$moved = array();
			$skipped = array();

			// The source's order, resolved once. get_purchase_order() joins its lines,
			// so an order with none comes back empty - which is the same answer as
			// having no order at all, and wants the same treatment.
			$source_order = $articles_active
				? $this->sopurchase_order->get_purchase_order(0, 'allocation', $source_id)
				: array();

			$source_order_id = !empty($source_order['order_id']) ? (int)$source_order['order_id'] : 0;
			$carry_order = $source_order_id && !empty($source_order['lines']) && (int)$application_id;

			$member_ids = $this->bo->so->get_unlocked_group_member_ids($allocation_group_id, $source_id, $from_);

			foreach ($member_ids as $member_id)
			{
				$member = $this->bo->read_single($member_id);

				if (!$member)
				{
					continue;
				}
				if (!empty($member['completed']))
				{
					$skipped[$member_id] = 'skipped_completed';
					continue;
				}

				$member_cost = $cost;

				if ($carry_order)
				{
					$carried = $this->sopurchase_order->cascade_order_to_allocation(
						$source_order_id, $application_id, $member_id);

					if ($carried['status'] !== 'written')
					{
						$skipped[$member_id] = $carried['status'];
						continue;
					}

					// The receipt, not the request: this is what the member's order now
					// totals, tax included. It should equal $cost, and if a rounding
					// artefact ever makes it not, the order is the one that gets invoiced.
					if ($carried['sum'] !== null)
					{
						$member_cost = $carried['sum'];
					}
				}

				// A fixed string rather than lang('cost is set'): that key is emitted by
				// seven other call sites, so a history row carrying it says nothing about
				// where the price came from. A cascade has to stay recognisable as one
				// after the fact.
				$this->add_cost_history($member, 'Pris kopiert fra tildeling i serien', $member_cost);
				$member['cost'] = $member_cost;
				$this->bo->update($member);
				$moved[] = $member_id;
			}

			if (!$overwrite_locked)
			{
				$this->report_cascade_skips($skipped);
				return $moved;
			}

			foreach ($this->bo->so->get_locked_group_member_ids($allocation_group_id, $source_id, $from_) as $member_id)
			{
				$member = $this->bo->read_single($member_id);
				if (!$member)
				{
					continue;
				}
				if (!empty($member['completed']))
				{
					$skipped[$member_id] = 'skipped_completed';
					continue;
				}
				$member_cost = $cost;

				if ($carry_order)
				{
					$carried = $this->sopurchase_order->cascade_order_to_allocation(
						$source_order_id, $application_id, $member_id);

					if ($carried['status'] !== 'written')
					{
						$skipped[$member_id] = $carried['status'];
						continue;
					}

					if ($carried['sum'] !== null)
					{
						$member_cost = $carried['sum'];
					}
				}

				// Its own literal, for the same reason the cascade has one: overwriting
				// a price an officer typed is a different event from moving one nobody
				// touched, and six months later the history row is all that is left of
				// the distinction.
				$this->bo->so->update_price_only($member_id, $member_cost, $this->current_account_fullname(),
					'Pris kopiert fra tildeling i serien (overskrev manuell pris)');
				$moved[] = $member_id;
			}

			$this->report_cascade_skips($skipped);

			return $moved;
		}

		/**
		 * Say out loud which occurrences the cascade refused to touch.
		 *
		 * A skip here is never a failure - it is the feature declining to re-price
		 * something that has already been invoiced or exported - but it is the one
		 * outcome an officer cannot see from the result page, because the skipped
		 * occurrence looks exactly like one the cascade never reached. Silence would
		 * leave him believing the whole series moved.
		 *
		 * The text is a fixed Norwegian literal, like the history comments this
		 * feature already writes. Adding a translation key would be the tidier
		 * answer and is left for whoever owns the .lang files.
		 */
		protected function report_cascade_skips( $skipped )
		{
			if (empty($skipped))
			{
				return;
			}

			$reasons = array(
				'skipped_billed'	 => 'allerede fakturert',
				'skipped_exported'	 => 'allerede eksportert',
				'skipped_no_order'	 => 'mangler ordre',
				'skipped_completed' => 'allerede behandlet for betaling',
			);

			$parts = array();

			foreach ($skipped as $member_id => $status)
			{
				$why = isset($reasons[$status]) ? $reasons[$status] : $status;
				$parts[] = "#{$member_id} ({$why})";
			}

			Cache::message_set('Prisen ble ikke kopiert til alle tildelinger i serien.'
				. ' Disse er uendret: ' . implode(', ', $parts) . '.', 'error');
		}

		/**
		 * The two numbers behind the price dialogs, answered from the database.
		 *
		 * The browser knows which allocation is on screen and nothing else. It does
		 * not know how many occurrences share this one's recurrence group, which of
		 * them start later, or which carry a price somebody typed by hand - and the
		 * second dialog asks the officer to overwrite exactly those. A count he is
		 * about to make a destructive decision on is not something to derive from
		 * whatever the page happens to be holding, so it is derived here, per scope,
		 * from bb_allocation.
		 *
		 * The strings come back with it. The client-side lang() is DOM-backed and
		 * fails silently to the raw key, and these dialogs are built entirely in
		 * script with nothing in the template to read a translation off; sending the
		 * text along with the numbers removes the failure mode instead of guarding
		 * against it.
		 *
		 * Read-only. Nothing here writes.
		 */
		public function cascade_preview()
		{
			$id = Sanitizer::get_var('id', 'int');
			$allocation = $this->bo->read_single($id);

			if (!$allocation)
			{
				self::sendJsonResponse(array('grouped' => false), 404);
			}

			$group = !empty($allocation['allocation_group_id']) ? (int)$allocation['allocation_group_id'] : 0;

			$scopes = array(
				// "this" is the scope that reaches nothing, so its counts are not a
				// query result - they are what the scope means.
				'this' => array('total' => 0, 'locked' => 0),
				'future' => $this->bo->so->get_group_scope_summary($group, $id, $allocation['from_']),
				'all' => $this->bo->so->get_group_scope_summary($group, $id),
			);

			// The warning sentence is built here, per scope, rather than shipped as a
			// template for the browser to fill in. Its two numbers are the whole
			// content of the warning - they are what the officer weighs an overwrite
			// against - so the server says them itself and nothing downstream gets an
			// opportunity to count differently.
			foreach ($scopes as $name => $scope)
			{
				$scopes[$name]['conflict_body'] = lang('overwrite_manual_prices_question', $scope['locked'], $scope['total']);
			}

			self::sendJsonResponse(array(
				'grouped' => $group > 0,
				'scopes' => $scopes,
				'labels' => array(
					'scope_title' => lang('price_applies_to_several_occurrences'),
					'scope_body' => lang('which_occurrences_get_new_price'),
					'scope_this' => lang('update_this_occurrence'),
					'scope_future' => lang('update_future_occurrences'),
					'scope_all' => lang('update_all_occurrences'),
					'conflict_title' => lang('some_occurrences_have_own_price'),
					'overwrite_all' => lang('overwrite_all_prices'),
					'keep_manual' => lang('keep_manual_prices'),
					// Its own key rather than lang('Cancel'): booking's 'cancel' is
					// "Tilbake", which is what the link back to the list says, and this
					// button abandons an unsaved edit instead. lang('common.cancel') is
					// not the way round it either - that lookup cannot reach common (see
					// Translation::translate, the $only_common branch).
					'cancel' => lang('cancel_price_update'),
				),
			));
		}

		/**
		 * The season a recurring series is put in where nobody chose one for it: the
		 * wizard's prefill, and a date of the series outside the season the officer
		 * did choose. Picked out of $seasons in the order they were read. A building
		 * can have several active seasons over the same dates, each holding its own
		 * resources, so the one holding the most of the series' resources wins;
		 * between equals the first one read does, and the caller's ORDER BY settles
		 * it.
		 *
		 * @param array $seasons seasons as read, each with its 'resources'
		 * @param array $resource_ids the series' resources
		 * @return int|null
		 */
		private function pick_recurring_season( array $seasons, array $resource_ids )
		{
			$season_id = null;
			$most_held = -1;

			foreach ($seasons as $season)
			{
				$held = count(array_intersect($resource_ids, !empty($season['resources']) ? $season['resources'] : array()));
				if ($held > $most_held)
				{
					$season_id = (int)$season['id'];
					$most_held = $held;
				}
			}

			return $season_id;
		}

		public function add()
		{
			$isJsonRequest = self::handleJsonPost();
			$errors = array();
			$step = Sanitizer::get_var('step', 'int', 'REQUEST', 1);
			$invalid_dates = array();
			$valid_dates = array();

			// Handle recurring application pre-fill early
			$recurring_app_id = Sanitizer::get_var('recurring_application_id', 'int', 'GET');
			$skip_conflicts = Sanitizer::get_var('skip_conflicts', 'int', 'GET', 0);
			$allocation = array();
			if ($recurring_app_id) {
	
				// Load the application data
				$application_bo = createObject('booking.boapplication');
				$recurring_app = $application_bo->read_single($recurring_app_id);

	
				if ($recurring_app && !empty($recurring_app['recurring_info'])) {
					// Parse recurring info - handle both string and already parsed array
					$recurring_data = is_string($recurring_app['recurring_info']) 
						? json_decode($recurring_app['recurring_info'], true) 
						: $recurring_app['recurring_info'];

					if ($recurring_data && is_array($recurring_data)) {
						// Pre-fill recurring form data
						$_POST['field_interval'] = $recurring_data['field_interval'] ?? 1;
						$_POST['repeat_until'] = $recurring_data['repeat_until'] ?? '';
						// Handle outseason checkbox - convert 1 to 'on' for checkbox
						$_POST['outseason'] = ($recurring_data['outseason'] ?? false) ? 'on' : false;
					}

					// Pre-fill application data
					$allocation['application_id'] = $recurring_app['id'];
					$allocation['building_id'] = $recurring_app['building_id'];
					$allocation['building_name'] = $recurring_app['building_name'];
					
					// Set season based on application dates - find season that contains the first application date.
					// Only while the officer has not chosen one: the form posts back to this
					// same URL, recurring_application_id and all, so this runs again on every
					// step, and a season picked on the form has to survive it.
					$resource_ids = !empty($recurring_app['resources']) ? $recurring_app['resources'] : array();
					if (!Sanitizer::get_var('season_id', 'int', 'POST') && !empty($recurring_app['dates']) && is_array($recurring_app['dates'])) {
						$first_date = $recurring_app['dates'][0];
						$app_date = date('Y-m-d', strtotime($first_date['from_']));

						// Find seasons for this building that are active and contain the application date.
						// All of them, in a fixed order, so the pick never rests on how the rows
						// happen to come back.
						$matching_seasons = $this->season_bo->read(array(
							'filters' => array(
								'active' => 1,
								'building_id' => $recurring_app['building_id'],
								'where' => array(
									"%%table%%.from_ <= '{$app_date}'",
									"%%table%%.to_ >= '{$app_date}'"
								)
							),
							'sort' => array('from_', 'id'),
							'dir' => 'desc',
							'results' => -1
						));
						$season_id = $this->pick_recurring_season($matching_seasons['results'], $resource_ids);

						if (!$season_id) {
							// Fallback to current active season if no matching season found
							$current_seasons = $this->season_bo->read(array('filters' => array('active' => 1, 'building_id' => $recurring_app['building_id']), 'sort' => array('to_', 'id'), 'dir' => 'desc', 'results' => -1));
							$season_id = $this->pick_recurring_season($current_seasons['results'], $resource_ids);
						}

						if ($season_id) {
							$allocation['season_id'] = $season_id;
							$_POST['season_id'] = $season_id;
						}
					}

					// Pre-fill organization data if available
					if (!empty($recurring_app['customer_organization_id'])) {
						$allocation['organization_id'] = $recurring_app['customer_organization_id'];
						$allocation['organization_name'] = $recurring_app['customer_organization_name'];
						$_POST['organization_id'] = $recurring_app['customer_organization_id'];
						$_POST['organization_name'] = $recurring_app['customer_organization_name'];
					} elseif (!empty($recurring_app['customer_organization_number'])) {
						// Handle organization by number
						$organizations = createObject('booking.soorganization')->read(array('results' => -1, 'filters' => array('organization_number' => $recurring_app['customer_organization_number'], 'active' => 1)));
						if (!empty($organizations['results'][0])) {
							$allocation['organization_id'] = $organizations['results'][0]['id'];
							$allocation['organization_name'] = $organizations['results'][0]['name'];
							$_POST['organization_id'] = $organizations['results'][0]['id'];
							$_POST['organization_name'] = $organizations['results'][0]['name'];
						}
					}

					// Pre-fill resource data
					if (!empty($recurring_app['resources']) && is_array($recurring_app['resources'])) {
						$allocation['resources'] = $recurring_app['resources'];
						$_POST['resources'] = $recurring_app['resources'];
					}

					// Pre-fill time data from first date
					if (!empty($recurring_app['dates']) && is_array($recurring_app['dates'])) {
						$first_date = $recurring_app['dates'][0];
						$from_date = new DateTime($first_date['from_']);
						$to_date = new DateTime($first_date['to_']);

						// Set datetime values in user's preferred format for the allocation array
						$dateformat = $this->userSettings['preferences']['common']['dateformat'];
						$allocation['from_'] = $from_date->format("{$dateformat} H:i");
						$allocation['to_'] = $to_date->format("{$dateformat} H:i");
						
						// Set timestamps for jqcal2 listeners (this is the key!)
						$_timeFrom = $from_date->getTimestamp();
						$_timeTo = $to_date->getTimestamp();

						// Set the weekday for recurring logic
						$weekday = strtolower($from_date->format('l'));
						$_POST['weekday'] = $weekday;
					}

						}
			}

			if ($_SERVER['REQUEST_METHOD'] == 'POST')
			{
				$season = $this->season_bo->read_single(Sanitizer::get_var('season_id', 'int'));
				array_set_default($_POST, 'resources', array());

				if(Sanitizer::get_var('customer_organization_id', 'bool', 'POST'))
				{
					$_POST['organization_id'] = Sanitizer::get_var('customer_organization_id', 'int');
					$_POST['organization_name'] = Sanitizer::get_var('customer_organization_name', 'string');
				}

				if(empty($_POST['organization_id']))
				{
					$application_id = Sanitizer::get_var('application_id', 'int', 'POST');
					if($application_id)
					{
						$application = createObject('booking.boapplication')->read_single($application_id);
						if($organization_number = $application['customer_organization_number'])
						{
							$organizations = createObject('booking.soorganization')->read(array('results' => -1, 'filters' => array('organization_number' => $organization_number,
								'active' => 1)));

							if (!empty($organizations['results'][0])) {
								$_POST['organization_id'] = $organizations['results'][0]['id'];
								$_POST['organization_name'] = $organizations['results'][0]['name'];
							}
						}
					}

				}

				$post_allocation = extract_values($_POST, $this->fields);
			$allocation = array_merge($allocation, $post_allocation);
				$allocation['skip_bas'] = (int)Sanitizer::get_var('skip_bas', 'int');
				if ($_POST['cost'])
				{
					$this->add_cost_history($allocation, Sanitizer::get_var('cost_comment'), Sanitizer::get_var('cost', 'float'));
				}
				$allocation['active'] = '1';
				$allocation['completed'] = '0';
				// A new allocation is never price locked. Seeded here rather than left to
				// the column default because this entity is also handed to bo->update()
				// further down, and authorize_write() turns an absent key into a NULL.
				$allocation['price_locked'] = 0;

				$weekday = Sanitizer::get_var('weekday', 'string', 'POST');

				if(!$weekday)
				{
					$weekday = strtolower (date('l', phpgwapi_datetime::date_to_timestamp($_POST['from_'])));
				}

				$_POST['weekday'] = $weekday;

				$from_date = $_POST['from_'];
				$to_date = $_POST['to_'];
				$from_date_arr = explode(' ', $_POST['from_']);
				$to_date_arr = explode(' ', $_POST['to_']);
				if(count($from_date_arr) == 2)
				{
					$from_time = $from_date_arr[1];
					if(count($to_date_arr) == 2)
					{
						$to_time = $to_date_arr[1];
					}
					else
					{
						$to_time = $to_date_arr[0];
					}

//					$allocation['from_'] = strftime("%Y-%m-%d %H:%M", phpgwapi_datetime::date_to_timestamp($from_date_arr[0] . " " . $from_time));
					$allocation['from_'] = date('Y-m-d H:i', phpgwapi_datetime::date_to_timestamp($from_date_arr[0] . " " . $from_time));
//					$allocation['to_'] = strftime("%Y-%m-%d %H:%M", phpgwapi_datetime::date_to_timestamp($from_date_arr[0] . " " . $to_time));
					$allocation['to_'] = date('Y-m-d H:i', phpgwapi_datetime::date_to_timestamp($from_date_arr[0] . " " . $to_time));
				}
				else
				{
					$from_time = $_POST['from_'];
					$to_time = $_POST['to_'];
//					$allocation['from_'] = strftime("%Y-%m-%d %H:%M", strtotime($weekday . " " . $from_time));
					$allocation['from_'] = date('Y-m-d H:i', strtotime($weekday . " " . $from_time));
//					$allocation['to_'] = strftime("%Y-%m-%d %H:%M", strtotime($weekday . " " . $to_time));
					$allocation['to_'] = date('Y-m-d H:i', strtotime($weekday . " " . $to_time));

					if (($weekday != 'sunday' && date('w') > date('w', strtotime($weekday))) || (date('w') == '0' && date('w') < date('w', strtotime($weekday))))
					{
						if (!Sanitizer::get_var('weekday', 'string', 'POST'))
						{
//							$allocation['from_'] = strftime("%Y-%m-%d %H:%M", strtotime($weekday . " " . $from_date_arr[1]) - 60 * 60 * 24 * 7);
//							$allocation['to_'] = strftime("%Y-%m-%d %H:%M", strtotime($weekday . " " . $to_date_arr[1]) - 60 * 60 * 24 * 7);
							$allocation['from_'] = date('Y-m-d H:i', strtotime($weekday . " " . $from_date_arr[1]) - 60 * 60 * 24 * 7);
							$allocation['to_'] = date('Y-m-d H:i', strtotime($weekday . " " . $to_date_arr[1]) - 60 * 60 * 24 * 7);
						}
					}
				}

				$_POST['from_'] = $allocation['from_'];
				$_POST['to_'] = $allocation['to_'];

				// One-click create from an application (single-date path): derive the season from
				// building + date when none was supplied, mirroring the recurring branch's lookup.
				if (empty($allocation['season_id']) && !empty($allocation['building_id']) && !empty($allocation['from_']))
				{
					$season_date = date('Y-m-d', strtotime($allocation['from_']));
					$season_match = $this->season_bo->read(array('filters' => array(
						'active' => 1,
						'building_id' => $allocation['building_id'],
						'where' => array("%%table%%.from_ <= '{$season_date}'", "%%table%%.to_ >= '{$season_date}'")
					), 'results' => 1));
					if (!empty($season_match['results'][0]))
					{
						$allocation['season_id'] = $season_match['results'][0]['id'];
						$_POST['season_id'] = $allocation['season_id'];
					}
				}

				$errors = $this->bo->validate($allocation);

				if (!$errors)
				{
					$step++;
				}
				
				if ($errors  && Sanitizer::get_var('repeat_until', 'bool'))
				{
					$_POST['repeat_until'] = date("Y-m-d", phpgwapi_datetime::date_to_timestamp($_POST['repeat_until']));
				}
				else if (!$errors && ($_POST['outseason'] != 'on' && !Sanitizer::get_var('repeat_until', 'bool')))
				{
					try
					{
						$receipt = $this->bo->add($allocation);
						$allocation['id'] = $receipt['id'];

						/**
						 *
						 * Add purchase order from POST
						 */

						$temp_id = 'allocation_'. time();

						$purchase_order = $this->compile_purchase_order($temp_id, true);

						if(!empty($purchase_order['lines']) && empty($allocation['application_id']))
						{
							$purchase_order['application_id'] = -1;
							$purchase_order['reservation_type'] = 'allocation';
							$purchase_order['reservation_id'] = $allocation['id'];

							createObject('booking.sopurchase_order')->add_purchase_order($purchase_order);
						}
						else
						{
							$purchase_order_id = $this->sopurchase_order->copy_purchase_order_from_application($allocation, $receipt['id'], 'allocation');
							if($purchase_order_id)
							{
								$purchase_order_result =  $this->sopurchase_order->get_single_purchase_order($purchase_order_id);
								// No lines means the join returned no rows, so 'sum' is unset rather than zero.
								if (!empty($purchase_order_result['lines']))
								{
									$this->add_cost_history($allocation, lang('cost is set'), $purchase_order_result['sum']);
									$allocation['cost'] = $purchase_order_result['sum'];
									$this->bo->update($allocation);
								}
							}
						}

						$this->bo->so->update_id_string($allocation['id']);

						if ($isJsonRequest) {
							self::sendJsonResponse([
								'id' => $receipt['id'],
								'type' => 'allocation',
								'edit_url' => '/?menuaction=booking.uiallocation.show&id=' . $receipt['id'],
							], 201);
						}
						
						// Check if this came from recurring application and redirect back to application  
						$recurring_app_id = Sanitizer::get_var('recurring_application_id', 'int', 'GET');
						if ($recurring_app_id) {
							// Redirect to application with flag to open approve modal
							self::redirect(array('menuaction' => 'booking.uiapplication.show', 'id' => $recurring_app_id, 'open_approve_modal' => 1));
						} else {
							self::redirect(array('menuaction' => 'booking.uiallocation.show', 'id' => $receipt['id']));
						}
					}
					catch (booking_unauthorized_exception $e)
					{
						$errors['global'] = lang('Could not add object due to insufficient permissions');
					}
				}
				else if (($_POST['outseason'] == 'on' || Sanitizer::get_var('repeat_until', 'bool')) && !$errors && $step > 1)
				{

					if (Sanitizer::get_var('repeat_until', 'bool'))
					{
						// Use the parameter value if POST is empty
						$repeat_until_date = !empty($_POST['repeat_until']) ? $_POST['repeat_until'] : Sanitizer::get_var('repeat_until', 'string');
						
						$repeat_until = phpgwapi_datetime::date_to_timestamp($repeat_until_date) + 60 * 60 * 24;
						/*hack to preserve dateformat for next step*/
						$_POST['repeat_until'] = date("Y-m-d", phpgwapi_datetime::date_to_timestamp($repeat_until_date));
					}
					else
					{
						$repeat_until = strtotime($season['to_']) + 60 * 60 * 24;
						$_POST['repeat_until'] = $season['to_'];
					}

					/**
					 *
					 * Add purchase order from session
					 */

					if ($step == 3)
					{
						$temp_id = Sanitizer::get_var('temp_id');
						$purchase_order = Cache::session_get('booking', $temp_id);

						// One recurrence group per run of the wizard. It survives the
						// unset($allocation['id']) at the top of the loop below, so every
						// member this run creates is written with the same group id.
						$allocation['allocation_group_id'] = $this->bo->so->next_allocation_group_id();
					}


					$max_dato = strtotime($_POST['to_']); // highest date from input
					$interval = $_POST['field_interval'] * 60 * 60 * 24 * 7; // weeks in seconds
					$i = 0;
					$last_successful_id = null;
					$template_allocations = array();
					
					// calculating valid and invalid dates from the first booking's to-date to the repeat_until date is reached
					// the form from step 1 should validate and if we encounter any errors they are caused by double bookings.
					while (($max_dato + ($interval * $i)) <= $repeat_until)
					{
						// Clear id from previous iteration to avoid updating instead of inserting
						unset($allocation['id']);

						$fromdate = date('Y-m-d H:i', strtotime($_POST['from_']) + ($interval * $i));
						$todate = date('Y-m-d H:i', strtotime($_POST['to_']) + ($interval * $i));
						$allocation['from_'] = $fromdate;
						$allocation['to_'] = $todate;

						// Update season_id for each date - it may span different seasons. A date
						// inside the season the officer chose keeps it; only a date outside it is
						// given another, picked the same way as the prefill. The date's season goes
						// on its own copy, never on $allocation: $allocation keeps the officer's,
						// and step 2 renders it into the form that Lagre posts.
						$occurrence = $allocation;
						$iter_date = date('Y-m-d', strtotime($fromdate));
						if (!empty($season['id']) && strtotime($season['from_']) <= strtotime($iter_date) && strtotime($season['to_']) >= strtotime($iter_date)) {
							$occurrence['season_id'] = $season['id'];
						} else {
							$iter_seasons = $this->season_bo->read(array(
								'filters' => array(
									'active' => 1,
									'building_id' => $allocation['building_id'],
									'where' => array(
										"%%table%%.from_ <= '{$iter_date}'",
										"%%table%%.to_ >= '{$iter_date}'"
									)
								),
								'sort' => array('from_', 'id'),
								'dir' => 'desc',
								'results' => -1
							));
							$iter_season_id = $this->pick_recurring_season($iter_seasons['results'], (array)$allocation['resources']);
							if ($iter_season_id) {
								$occurrence['season_id'] = $iter_season_id;
							}
						}
						// If no season found, keep the officer's season_id and let validation catch it

						$err = $this->bo->validate($occurrence);
						if ($err)
						{
							// If skip_conflicts is enabled, don't save invalid dates - just skip them
							if (!$skip_conflicts) {
								$invalid_dates[$i]['from_'] = $fromdate;
								$invalid_dates[$i]['to_'] = $todate;
								
								// Get conflict details for display
								$conflicts = $this->get_conflict_details($allocation['resources'], $fromdate, $todate);
								$conflict_details = array();
								$conflict_links = array();
								
								foreach ($conflicts as $conflict) {
									$conflict_name = $conflict['name'];
									$conflict_details[] = $conflict_name;
									$conflict_links['item_' . count($conflict_links)] = array(
										'name' => $conflict_name,
										'link' => $conflict['link'],
										'type' => $conflict['type']
									);
								}
								
								$invalid_dates[$i]['conflict_details'] = implode(', ', $conflict_details);
								$invalid_dates[$i]['conflict_links'] = $conflict_links;
								$invalid_dates[$i]['conflict_count'] = count($conflicts);
							}
							// Move to next iteration without creating allocation
						}
						else
						{
							$valid_dates[$i]['from_'] = $fromdate;
							$valid_dates[$i]['to_'] = $todate;
							
							if ($step == 3)
							{
								try
								{
									$receipt = $this->bo->add($occurrence);
									$allocation['id'] = $receipt['id'];
									$last_successful_id = $receipt['id'];
									$this->bo->so->update_id_string($allocation['id']);

									if(!empty($purchase_order['lines']) && empty($allocation['application_id']))
									{
										$purchase_order['application_id'] = -1;
										$purchase_order['reservation_type'] = 'allocation';
										$purchase_order['reservation_id'] = $allocation['id'];

										createObject('booking.sopurchase_order')->add_purchase_order($purchase_order);
									}
									else
									{
										$purchase_order_id = $this->sopurchase_order->copy_purchase_order_from_application($allocation, $receipt['id'], 'allocation');
										if($purchase_order_id)
										{
											$purchase_order_result =  $this->sopurchase_order->get_single_purchase_order($purchase_order_id);
											// No lines means the join returned no rows, so 'sum' is unset rather than zero.
											if (!empty($purchase_order_result['lines']))
											{
												$this->add_cost_history($allocation, lang('cost is set'), $purchase_order_result['sum']);
												$allocation['cost'] = (float)$purchase_order_result['sum'];
												// Written with this date's season, not the officer's
												$this->bo->update(array_merge($allocation, array('season_id' => $occurrence['season_id'])));
											}
										}
									}

									if (!isset($template_allocations[$occurrence['season_id']]))
									{
										$template_allocations[$occurrence['season_id']] = array_merge($allocation, array('season_id' => $occurrence['season_id']));
									}
								}
								catch (booking_unauthorized_exception $e)
								{
									$errors['global'] = lang('Could not add object due to insufficient permissions');
								}
							}
						}
						$i++;
					}
					
					if ($step == 3)
					{
						$this->save_series_templates($template_allocations);
						
						// Check if this came from recurring application and redirect back to application
						$recurring_app_id = Sanitizer::get_var('recurring_application_id', 'int', 'GET');
						if ($recurring_app_id && $last_successful_id) {
							// Redirect to application with flag to open approve modal
							self::redirect(array('menuaction' => 'booking.uiapplication.show', 'id' => $recurring_app_id, 'open_approve_modal' => 1));
						} elseif ($last_successful_id) {
							self::redirect(array('menuaction' => 'booking.uiallocation.show', 'id' => $last_successful_id));
						} else {
							self::redirect(array('menuaction' => 'booking.uiallocation.index'));
						}
					}
				}
			}
			// Single-date create failed (e.g. a collision) — return conflict details as JSON so the
			// caller can show the overlap inline instead of navigating away. Recurring conflicts are
			// already reported per-date above; this covers the single-date path only.
			if ($isJsonRequest && $errors && $_POST['outseason'] != 'on' && !Sanitizer::get_var('repeat_until', 'bool'))
			{
				$conflict_details = array();
				$conflict_links = array();
				foreach ($this->get_conflict_details($allocation['resources'], $allocation['from_'], $allocation['to_']) as $conflict)
				{
					$conflict_details[] = $conflict['name'];
					$conflict_links['item_' . count($conflict_links)] = $conflict;
				}
				self::sendJsonResponse(array(
					'errors'           => $errors,
					'conflict_details' => implode(', ', $conflict_details),
					'conflict_links'   => $conflict_links,
					'conflict_count'   => count($conflict_details),
				), 422);
			}

			if (Sanitizer::get_var('building_name', 'string') == '' && empty($allocation['building_name']))
			{

				array_set_default($allocation, 'resources', array());
				$weekday = 'monday';
			}
			else
			{
				$dateformat =  Sanitizer::get_var('dateformat', 'string');
				$dateTimeFrom = Sanitizer::get_var('from_', 'string');
				$dateTimeTo = Sanitizer::get_var('to_', 'string');
				
				// Handle pre-filled datetime from recurring application
				if (empty($dateTimeFrom) && !empty($allocation['from_'])) {
					$dateTimeFrom = $allocation['from_']; // Use as-is from recurring pre-fill
					// Don't force dateformat since allocation['from_'] is already in ISO format
				}
				if (empty($dateTimeTo) && !empty($allocation['to_'])) {
					$dateTimeTo = $allocation['to_']; // Use as-is from recurring pre-fill
				}
				
				if(is_array($dateTimeFrom))
				{
					$dateTimeFrom = $dateTimeFrom[0];
					$dateTimeTo = $dateTimeTo[0];
				}
				$dateTimeFromE = explode(" ", $dateTimeFrom);
				$dateTimeToE = explode(" ", $dateTimeTo);
				if ($dateTimeFrom < 14)
				{
					$timeFrom = $dateTimeFrom;
					$timeTo = $dateTimeTo;
				}
				else
				{
					$timeFrom = end($dateTimeFromE);
					$timeTo = end($dateTimeToE);
				}

				array_set_default($allocation, 'resources', array(Sanitizer::get_var('resource', 'int')));
				array_set_default($allocation, 'building_id', Sanitizer::get_var('building_id', 'int'));
				array_set_default($allocation, 'building_name', Sanitizer::get_var('building_name', 'string'));
				array_set_default($allocation, 'from_', $timeFrom);
				array_set_default($allocation, 'to_', $timeTo);
				$weekday = Sanitizer::get_var('weekday', 'string');

			}

			$this->flash_form_errors($errors);
			phpgwapi_js::getInstance()->validate_file('alertify', 'alertify.min', 'phpgwapi');
			phpgwapi_css::getInstance()->add_external_file('phpgwapi/js/alertify/css/alertify.min.css');
			phpgwapi_css::getInstance()->add_external_file('phpgwapi/js/alertify/css/themes/bootstrap.min.css');
			self::add_javascript('booking', 'base', 'allocation.js');

			$allocation['resources_json'] = json_encode(array_map('intval', $allocation['resources']));

			// Check if this came from a recurring application - if so, route back to application
			$recurring_app_id = Sanitizer::get_var('recurring_application_id', 'int', 'GET');
			if ($recurring_app_id) {
				$allocation['cancel_link'] = self::link(array('menuaction' => 'booking.uiapplication.show', 'id' => $recurring_app_id));
			} else {
				$allocation['cancel_link'] = self::link(array('menuaction' => 'booking.uiallocation.index'));
			}

			array_set_default($allocation, 'cost', '0');

//			$_timeFrom = $timeFrom ? $timeFrom : '';
			$_timeTo = $timeTo ? $timeTo : '';

			$tabs = array();
			$tabs['generic'] = array('label' => lang('Allocation New'), 'link' => '#allocation_new');
			$active_tab = 'generic';

			$allocation['tabs'] = phpgwapi_jquery::tabview_generate($tabs, $active_tab);
			$allocation['validator'] = phpgwapi_jquery::formvalidator_generate(array('date', 'security'));

			if ($step < 2)
			{
				if($dateformat == 'Y-m-d' && $_SERVER['REQUEST_METHOD'] == 'GET')
				{
					$_dateformat = $this->userSettings['preferences']['common']['dateformat'];
					$allocation['from_'] = date("{$_dateformat} H:i",strtotime($dateTimeFrom));
					$_timeFrom = strtotime($dateTimeFrom);
					$allocation['to_'] = date("{$_dateformat} H:i",strtotime($dateTimeTo));
					$_timeTo = strtotime($dateTimeTo);
				}
				else
				{
					$allocation['from_'] = $dateTimeFrom;
					$_timeFrom = phpgwapi_datetime::date_to_timestamp($dateTimeFrom);
					$allocation['to_'] = $dateTimeTo;
					$_timeTo = phpgwapi_datetime::date_to_timestamp($dateTimeTo);
				}
				if ($_SERVER['REQUEST_METHOD'] == 'POST' && $errors)
				{
	//				$allocation['from_'] = strftime("%H:%M", strtotime($_POST['weekday'] . " " . $_POST['from_']));
	//				$allocation['to_'] = strftime("%H:%M", strtotime($_POST['weekday'] . " " . $_POST['to_']));
	//				$_timeFrom = $allocation['from_'];
	//				$_timeTo = $allocation['to_'];
				}

				$jqcal2 =createObject('phpgwapi.jqcal2');
				$jqcal2->add_listener('field_repeat_until', 'date');
				$jqcal2->add_listener('field_from', 'datetime', $_timeFrom);
				$jqcal2->add_listener('field_to', 'datetime', $_timeTo);

				$config = CreateObject('phpgwapi.config', 'booking')->read();

				if( !empty($config['activate_application_articles']))
				{
					self::add_javascript('booking', 'base', 'purchase_order_edit.js');
				}

				self::render_template_xsl('allocation_new', array(
					'allocation'	 => $allocation,
					'step'			 => $step,
					'interval'		 => $_POST['field_interval'],
					'outseason'		 => $_POST['outseason'],
					'repeat_until'	 => pretty_timestamp($_POST['repeat_until']),
					'outseason'		 => $_POST['outseason'],
					'weekday'		 => $weekday,
					'tax_code_list'	 => json_encode(execMethod('booking.bogeneric.read', array('location_info' => array('type' => 'tax', 'order' => 'id')))),
					'config'		 => $config
				));
			}
			else if ($step == 2)
			{

				$temp_id = 'allocation_'. time();

				$this->compile_purchase_order($temp_id);

				self::render_template_xsl('allocation_new_preview', array('allocation' => $allocation,
					'step' => $step,
					'temp_id' => $temp_id,
					'outseason' => $_POST['outseason'],
					'interval' => $_POST['field_interval'],
					'repeat_until' => pretty_timestamp($_POST['repeat_until']),
					'weekday' => $weekday,
					'from_date' => $from_date,
					'to_date' => $to_date,
					'valid_dates' => $valid_dates,
					'invalid_dates' => $invalid_dates
				));
			}
		}

		/**
		 * Keep one weekly slot per season receiving a successfully saved occurrence.
		 * Dates and recurrence intervals are deliberately not part of a week template.
		 * Template failures must not undo the allocations already saved by the wizard.
		 */
		protected function save_series_templates(array $allocations)
		{
			foreach ($allocations as $allocation)
			{
				$template = array(
					'id' => null,
					'season_id' => $allocation['season_id'],
					'organization_id' => $allocation['organization_id'],
					'cost' => $allocation['cost'],
					'resources' => $allocation['resources'],
					'wday' => (int)date('N', strtotime($allocation['from_'])),
					'from_' => date('H:i:s', strtotime($allocation['from_'])),
					'to_' => date('H:i:s', strtotime($allocation['to_'])),
				);

				$order = $this->sopurchase_order->get_purchase_order(0, 'allocation', $allocation['id']);
				$articles = array();
				foreach ($order['lines'] ?? array() as $line)
				{
					$articles[] = implode('_', array(
						$line['article_mapping_id'], $line['quantity'], $line['tax_code'],
						$line['overridden_unit_price'], $line['parent_mapping_id']
					));
				}
				$template['articles'] = $articles ? json_encode($articles, JSON_THROW_ON_ERROR) : null;

				$db = $this->season_bo->so_wtemplate_alloc->get_db();
				$exception_on_error = $db->Exception_On_Error;
				$db->Exception_On_Error = true;
				try
				{
					$this->season_bo->authorize_write($template['season_id']);
					$errors = $this->season_bo->validate_wtemplate_alloc($template);
					if (!$errors)
					{
						$this->season_bo->add_wtemplate_alloc($template);
					}
				}
				catch (booking_unauthorized_exception $e)
				{
					$errors = array(array(lang('Could not add object due to insufficient permissions')));
				}
				catch (PDOException $e)
				{
					$db->transaction_abort();
					error_log('Could not save allocation series week template: ' . $e->getMessage());
					$errors = array(array(lang('Could not save week template')));
				}
				finally
				{
					$db->Exception_On_Error = $exception_on_error;
				}

				if ($errors)
				{
					$messages = array();
					foreach ($errors as $field_errors)
					{
						foreach ((array)$field_errors as $message)
						{
							$messages[] = $message;
						}
					}
					Cache::message_set(lang('series_template_not_saved', $allocation['season_id'], implode(', ', $messages)), 'error');
				}
			}
		}

		private function compile_purchase_order($temp_id, $ret = false)
		{
			/**
			 * Start dealing with the purchase_order..
			 */
			$purchase_order = array('status' => 0, 'customer_id' => -1, 'lines' => array());
			$selected_articles = (array)Sanitizer::get_var('selected_articles');

			foreach ($selected_articles as $selected_article)
			{
				$_article_info = explode('_', $selected_article);

				if(empty($_article_info[0]))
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

			if($ret)
			{
				return $purchase_order;
			}
			else
			{
				Cache::session_set('booking', $temp_id , $purchase_order);
			}

		}

		private function send_mailnotification_to_organization( $organization, $subject, $body )
		{
			$send = CreateObject('phpgwapi.send');

			$config = CreateObject('phpgwapi.config', 'booking');
			$config->read();
			$from = isset($config->config_data['email_sender']) && $config->config_data['email_sender'] ? $config->config_data['email_sender'] : "noreply<noreply@{$this->serverSettings['hostname']}>";

			if (strlen(trim($body)) == 0)
			{
				return false;
			}

			foreach ($organization['contacts'] as $contact)
			{
				if (strlen($contact['email']) > 0)
				{
					try
					{
						$send->msg('email', $contact['email'], $subject, $body, '', '', '', $from, 'AktivKommune', 'html');
					}
					catch (Exception $e)
					{

					}
				}
			}
		}

		public function edit()
		{
			$id = Sanitizer::get_var('id', 'int');
			if (!$id)
			{
				phpgw::no_access('booking', lang('missing id'));
			}
			$allocation = $this->bo->read_single($id);

			if(!$allocation)
			{
				phpgw::no_access('booking', lang('missing entry. Id %1 is invalid', $id));
			}

			// The price as it stands in the database, taken before anything in this
			// request can move it. The cascade decision below is made against this and
			// not against $_POST['cost_orig']: that is a hidden field, so the client
			// that claims the price changed is also the client that supplies the
			// baseline it is compared to.
			$stored_cost = isset($allocation['cost']) ? (float)$allocation['cost'] : null;

			// The start time as stored, for the same reason. "Oppdater fremtidige"
			// means "from this occurrence onwards", and the occurrence the officer
			// pointed at is the one that was on screen - not a new date he may be
			// moving it to in the same save. cascade_preview() counted against this
			// value, so the cascade has to bound itself by it or the dialog told him
			// something that did not happen.
			$stored_from = isset($allocation['from_']) ? $allocation['from_'] : null;

			$allocation['building'] = $this->building_bo->so->read_single($allocation['building_id']);
			$allocation['building_name'] = $allocation['building']['name'];
			$errors = array();
			$tabs = array();
			$tabs['generic'] = array('label' => lang('edit allocation'), 'link' => '#allocations_edit');
			$active_tab = 'generic';

			// Read up here rather than beside the render below, because the POST branch
			// needs to know whether articles are on before it can decide what the price
			// even is.
			$config = CreateObject('phpgwapi.config', 'booking')->read();
			$articles_active = !empty($config['activate_application_articles']);
			$completed_order_summary = $articles_active && !empty($allocation['completed']);
			$order_resources = $allocation['resources'];
			$order_application_id = (int)($allocation['application_id'] ?? 0);
			$completed_reservation = null;
			$can_edit_completed_order = false;
			$completed_order_edit_requested = $_SERVER['REQUEST_METHOD'] === 'POST'
				? (int)Sanitizer::get_var('completed_reservation_id', 'int', 'POST') : 0;
			if ($completed_order_summary)
			{
				$completed_bo = createObject('booking.bocompleted_reservation');
				$completed_reservation = $completed_bo->so->find_for_order_edit('allocation', $id);
				if ($completed_reservation)
				{
					$building_role = $completed_bo->accessable_buildings($this->userSettings['id']);
					$can_edit_completed_order = isset($this->userSettings['apps']['admin'])
						|| in_array($completed_reservation['building_id'], $building_role);
				}
			}

			if ($_SERVER['REQUEST_METHOD'] == 'POST')
			{
				$allocation['skip_bas'] = (int)Sanitizer::get_var('skip_bas', 'int');
				$_POST['from_'] = ($_POST['from_']) ? date("Y-m-d H:i:s", phpgwapi_datetime::date_to_timestamp($_POST['from_'])) : $_POST['from_'];
				$_POST['to_'] = ($_POST['to_']) ? date("Y-m-d H:i:s", phpgwapi_datetime::date_to_timestamp($_POST['to_'])) : $_POST['to_'];
				array_set_default($_POST, 'resources', array());
				$allocation = array_merge($allocation, extract_values($_POST, $this->fields));
				if ($completed_order_summary && !$completed_order_edit_requested)
				{
					$allocation['cost'] = $stored_cost;
				}
				$organization = $this->organization_bo->read_single(intval(Sanitizer::get_var('organization_id', 'int', 'POST')));

				$errors = $this->bo->validate($allocation);
				if ($completed_order_edit_requested && (!$completed_order_summary || !$can_edit_completed_order
					|| $completed_order_edit_requested !== (int)($completed_reservation['id'] ?? 0)))
				{
					$errors['global'] = lang('Could not update object due to insufficient permissions');
				}
				if (!$errors)
				{
					try
					{
						if ($completed_order_summary)
						{
							if ($completed_order_edit_requested)
							{
								$db = \App\Database\Db::getInstance();
								try
								{
									$db->transaction_begin();
									$completed_so = $completed_bo->so;
									$locked = $completed_so->lock_for_order_update($completed_order_edit_requested, 'allocation', $id);
									$total = $completed_so->update_order_lines(
										$order_application_id, 'allocation', $id, $order_resources,
										(array)Sanitizer::get_var('selected_articles'), Sanitizer::get_var('order_snapshot', 'string', 'POST')
									);
									if ($total !== null)
									{
										$allocation['cost'] = $total;
									}
									$completed_so->update_order_cost($completed_order_edit_requested, $allocation['cost']);
									if ($allocation['cost'] != $stored_cost)
									{
										$this->add_cost_history($allocation, Sanitizer::get_var('cost_comment'), $allocation['cost']);
									}
									$receipt = $this->bo->update($allocation);
									$completed_so->refresh_export_totals($locked['exported']);
									if (!$db->transaction_commit())
									{
										throw new RuntimeException('Transaction failed.');
									}
								}
								catch (Throwable $e)
								{
									$db->transaction_abort();
									throw $e;
								}
							}
							else
							{
								$receipt = $this->bo->update($allocation);
							}
						}
						else
						{
							/**
							 * Start dealing with the purchase_order..
							 */
							$purchase_order = $this->compile_purchase_order(0, true);
							$purchase_order['application_id'] = !empty($allocation['application_id']) ? $allocation['application_id'] : -1;
							$purchase_order['reservation_type'] = 'allocation';
							$purchase_order['reservation_id'] = $id;

							// The total the machine derived from the article lines, and whether
							// it wrote its own history row for it.
							$purchase_order_sum = null;
							$purchase_order_logged = false;

							if(!empty($purchase_order['lines']))
							{
								$purchase_order_id = $this->sopurchase_order->add_purchase_order($purchase_order);
								$purchase_order_result =  $this->sopurchase_order->get_single_purchase_order($purchase_order_id);
								if($purchase_order_result['sum'])
								{
									$purchase_order_sum = (float)$purchase_order_result['sum'];
								}
								if($purchase_order_result['sum'] && $purchase_order_result['sum'] != $allocation['cost'])
								{
									$this->add_cost_history($allocation, lang('cost is set'), $purchase_order_result['sum']);
									$allocation['cost'] = $purchase_order_result['sum'];
									$purchase_order_logged = true;
								}
							}

							/** END purchase order */

							// What the price actually became this request. With articles on,
							// the cost field is readonly and purchase_order_edit.js is what
							// fills it, so the posted figure is the browser echoing itself and
							// the only trustworthy number is the one the purchase order just
							// derived - no lines, no derivation, no price change. With
							// articles off that script is never loaded (:955, :1177), nothing
							// else writes the field, and the posted cost is the officer's own.
							$effective_cost = $articles_active
								? $purchase_order_sum
								: (isset($allocation['cost']) ? (float)$allocation['cost'] : null);

							// cost is numeric(10,2); comparing at the column's own scale keeps
							// a float artefact from reading as a price change. A stored NULL is
							// no baseline at all, so any derived price counts as a change.
							$price_changed = ($effective_cost !== null)
								&& ($stored_cost === null || round($effective_cost, 2) !== round($stored_cost, 2));

							if ($price_changed && !$purchase_order_logged)
							{
								$this->add_cost_history($allocation, Sanitizer::get_var('cost_comment'), $effective_cost);
							}

							// The officer set this occurrence's price by hand this request, so record it: a later
							// "update all" from ANOTHER occurrence must be able to count it and warn. Only the SOURCE
							// of a change is marked here; members that merely RECEIVE the cascade are written by
							// cascade_group_price(), which never sets this flag. On a save with no price change,
							// price_locked keeps the value read from the DB row - a bare save marks nothing.
							if ($price_changed)
							{
								$allocation['price_locked'] = 1;
							}

							$receipt = $this->bo->update($allocation);

							// The price the officer set reaches the rest of the recurrence,
							// but only after his own allocation has actually been persisted.
							//
							// How far it reaches is what the scope dialog asked him, and an
							// ABSENT answer is not "do nothing": a form posted without these
							// fields - a script-less browser, a direct POST, anything written
							// against this endpoint before the dialogs existed - gets the
							// behaviour that shipped before them, which is a cascade to every
							// unlocked member of the group. Silence keeps the old contract; it
							// does not invent a new one.
							$cascade_scope = Sanitizer::get_var('cascade_scope', 'string', 'POST');

							if ($price_changed && !empty($allocation['allocation_group_id']) && $cascade_scope !== 'this')
							{
								$this->cascade_group_price(
									$allocation['allocation_group_id'],
									$allocation['id'],
									$effective_cost,
									$cascade_scope === 'future' ? $stored_from : null,
									(bool)Sanitizer::get_var('cascade_overwrite_locked', 'int', 'POST'),
									!empty($allocation['application_id']) ? (int)$allocation['application_id'] : 0,
									$articles_active
								);
							}
						}

						$this->bo->so->update_id_string($allocation['id']);
						$this->send_mailnotification_to_organization($organization, lang('Allocation changed'), Sanitizer::get_var('mail', 'html', 'POST'));
						self::redirect(array('menuaction' => 'booking.uiallocation.show', 'id' => $allocation['id']));
					}
					catch (booking_unauthorized_exception $e)
					{
						$errors['global'] = lang('Could not update object due to insufficient permissions');
					}
					catch (InvalidArgumentException $e)
					{
						$errors['global'] = lang($e->getMessage());
					}
				}
			}

			$allocation['from_'] = pretty_timestamp($allocation['from_']);
			$allocation['to_'] = pretty_timestamp($allocation['to_']);

			$this->flash_form_errors($errors);
			self::add_javascript('booking', 'base', 'allocation.js');
			self::add_template_file('purchase_order_summary');

			if ($articles_active)
			{
				if ($completed_order_summary)
				{
					$allocation['completed_order_summary'] = 1;
					if ($can_edit_completed_order && empty($completed_reservation['export_file_id']))
					{
						$allocation['completed_order_editable'] = 1;
						$allocation['completed_reservation_id'] = (int)$completed_reservation['id'];
						self::add_javascript('phpgwapi', 'dateformatter', 'dateformatter.js');
						self::add_javascript('booking', 'base', 'purchase_order_edit.js');
					}
					else
					{
						$this->add_completed_order_summary($allocation);
					}
				}
				elseif ($this->sopurchase_order->get_purchase_order(0, 'allocation', $allocation['id']))
				{
					self::add_javascript('booking', 'base', 'purchase_order_edit.js');
				}
			}
			if (empty($allocation['completed']) && !empty($allocation['application_id']))
			{
				self::add_javascript('booking', 'base', 'hospitality_order_show.js');
			}

			phpgwapi_js::getInstance()->validate_file('alertify', 'alertify.min', 'phpgwapi');
			phpgwapi_css::getInstance()->add_external_file('phpgwapi/js/alertify/css/alertify.min.css');
			phpgwapi_css::getInstance()->add_external_file('phpgwapi/js/alertify/css/themes/bootstrap.min.css');

			$allocation['resources_json'] = json_encode(array_map('intval', $allocation['resources']));
			$allocation['cancel_link'] = self::link(array('menuaction' => 'booking.uiallocation.show',
					'id' => $allocation['id']));
			$allocation['application_link'] = self::link(array('menuaction' => 'booking.uiapplication.show',
					'id' => $allocation['application_id']));
			$allocation['tabs'] = phpgwapi_jquery::tabview_generate($tabs, $active_tab);
			$allocation['validator'] = phpgwapi_jquery::formvalidator_generate(array('location',
					'date', 'security', 'file'));
			$cost_history = $this->bo->so->get_ordered_costs($id);

			$jqcal2 = createObject('phpgwapi.jqcal2');
			$jqcal2->add_listener('field_from', 'datetime', phpgwapi_datetime::date_to_timestamp($allocation['from_']));
			$jqcal2->add_listener('field_to', 'datetime', phpgwapi_datetime::date_to_timestamp($allocation['to_']));

			self::render_template_xsl('allocation_edit', array(
				'allocation' => $allocation,
				'cost_history' => $cost_history,
				'tax_code_list'	=> json_encode(execMethod('booking.bogeneric.read', array('location_info' => array('type' => 'tax', 'order' => 'id')))),
				'config'		 => $config,

				));
		}

		/**
		 * After a delete the officer lands on the application the allocation was
		 * made for; an allocation with no application goes back to the building calendar.
		 */
		private function redirect_after_delete( array $allocation )
		{
			if (!empty($allocation['application_id']))
			{
				self::redirect(array('menuaction' => 'booking.uiapplication.show', 'id' => $allocation['application_id']));
			}

			self::redirect(array('menuaction' => 'booking.uimassbooking.schedule', 'id' => $allocation['building_id']));
		}

		public function delete()
		{
			$id = Sanitizer::get_var('id', 'int');
			$outseason = Sanitizer::get_var('outseason', 'string');
			$recurring = Sanitizer::get_var('recurring', 'string');
			$repeat_until = Sanitizer::get_var('repeat_until', 'string');
			$field_interval = Sanitizer::get_var('field_interval', 'int');
			$allocation = $this->bo->read_single($id);
			$season = $this->season_bo->read_single($allocation['season_id']);
			$step = Sanitizer::get_var('step', 'string', 'REQUEST', 1);
			$errors = array();
			$invalid_dates = array();
			$valid_dates = array();


			if ($_SERVER['REQUEST_METHOD'] == 'POST')
			{

				$_POST['from_'] = date("Y-m-d H:i:s", phpgwapi_datetime::date_to_timestamp($_POST['from_']));
				$_POST['to_'] = date("Y-m-d H:i:s", phpgwapi_datetime::date_to_timestamp($_POST['to_']));
				$_POST['repeat_until'] = date("Y-m-d", phpgwapi_datetime::date_to_timestamp($_POST['repeat_until']));

				$from_date = $_POST['from_'];
				$to_date = $_POST['to_'];

				if ($_POST['recurring'] != 'on' && $_POST['outseason'] != 'on')
				{

					$err = $this->bo->so->check_for_booking($id);
					if ($err)
					{
						$errors['booking'] = lang('Could not delete allocation due to a booking still use it');
					}
					else
					{

						//	$err = $this->bo->so->delete_allocation($id);
						$err = $this->bo->delete($id);

						$this->redirect_after_delete($allocation);
					}
				}
				else
				{
					$step++;
					if ($_POST['recurring'] == 'on')
					{
						$repeat_until = strtotime($_POST['repeat_until']) + 60 * 60 * 24;
					}
					else
					{
						$repeat_until = strtotime($season['to_']) + 60 * 60 * 24;
						$_POST['repeat_until'] = $season['to_'];
					}

					$max_dato = strtotime($_POST['to_']); // highest date from input
					$interval = $_POST['field_interval'] * 60 * 60 * 24 * 7; // weeks in seconds
					$i = 0;
					// calculating valid and invalid dates from the first booking's to-date to the repeat_until date is reached
					// the form from step 1 should validate and if we encounter any errors they are caused by double bookings.

					while (($max_dato + ($interval * $i)) <= $repeat_until)
					{
						$fromdate = date('Y-m-d H:i', strtotime($_POST['from_']) + ($interval * $i));
						$todate = date('Y-m-d H:i', strtotime($_POST['to_']) + ($interval * $i));
						$allocation['from_'] = $fromdate;
						$allocation['to_'] = $todate;
						$fromdate = pretty_timestamp($fromdate);
						$todate = pretty_timestamp($todate);

						$id = $this->bo->so->get_allocation_id($allocation);
						if ($id)
						{
							$err = $this->bo->so->check_for_booking($id);
						}
						else
						{
							$err = true;
						}

						if ($err)
						{
							$invalid_dates[$i]['from_'] = $fromdate;
							$invalid_dates[$i]['to_'] = $todate;
						}
						else
						{
							$valid_dates[$i]['from_'] = $fromdate;
							$valid_dates[$i]['to_'] = $todate;
							if ($step == 3)
							{
						//		$stat = $this->bo->so->delete_allocation($id);
								$stat = $this->bo->delete($id);
							}
						}
						$i++;
					}
					if ($step == 3)
					{
						$this->redirect_after_delete($allocation);
					}
				}
			}

			$this->flash_form_errors($errors);
			self::add_javascript('booking', 'base', 'allocation.js');

			$from_raw = $allocation['from_'];
			$allocation['from_'] = pretty_timestamp($allocation['from_']);
			$allocation['to_'] = pretty_timestamp($allocation['to_']);

			$allocation['resources_json'] = json_encode(array_map('intval', (array)$allocation['resources']));
			$allocation['cancel_link'] = self::link(array('menuaction' => 'booking.uiallocation.show',
					'id' => $allocation['id']));
			$allocation['application_link'] = self::link(array('menuaction' => 'booking.uiapplication.show',
					'id' => $allocation['application_id']));

			$tabs = array();
			$tabs['generic'] = array('label' => lang('Allocation Delete'), 'link' => '#allocation_delete');
			$active_tab = 'generic';
			$allocation['tabs'] = phpgwapi_jquery::tabview_generate($tabs, $active_tab);

			$jqcal2 = createObject('phpgwapi.jqcal2');
			$jqcal2->add_listener('field_repeat_until', 'date');

			// Check if allocation is inside a cancellation deadline window
			$cancellation_warning = '';
			if (!empty($allocation['resources']) && !empty($allocation['from_']))
			{
				$from = new \DateTime($from_raw, new \DateTimeZone('Europe/Oslo'));
				$now = new \DateTime('now', new \DateTimeZone('Europe/Oslo'));
				$db = \App\Database\Db::getInstance();
				$resourceIds = array_map('intval', $allocation['resources']);
				$placeholders = implode(',', $resourceIds);
				$stmt = $db->prepare("SELECT name, cancellation_deadline_value, cancellation_deadline_unit FROM bb_resource WHERE id IN ({$placeholders})");
				$stmt->execute();
				while ($row = $stmt->fetch(\PDO::FETCH_ASSOC))
				{
					$seconds = self::deadlineToSeconds((int)$row['cancellation_deadline_value'], $row['cancellation_deadline_unit']);
					if ($seconds > 0)
					{
						$cutoff = (clone $from)->modify("-{$seconds} seconds");
						if ($now > $cutoff)
						{
							$cancellation_warning = lang('cancellation_deadline_warning', $row['name']);
							break;
						}
					}
				}
			}

			if ($step < 2)
			{
				self::render_template_xsl('allocation_delete', array('allocation' => $allocation,
					'recurring' => $recurring,
					'outseason' => $outseason,
					'interval' => $field_interval,
					'repeat_until' => $repeat_until,
					'cancellation_warning' => $cancellation_warning,
				));
			}
			elseif ($step == 2)
			{
				self::render_template_xsl('allocation_delete_preview', array('allocation' => $allocation,
					'step' => $step,
					'recurring' => $_POST['recurring'],
					'outseason' => $_POST['outseason'],
					'interval' => $_POST['field_interval'],
					'repeat_until' => pretty_timestamp($_POST['repeat_until']),
					'from_date' => pretty_timestamp($from_date),
					'to_date' => pretty_timestamp($to_date),
					'valid_dates' => $valid_dates,
					'invalid_dates' => $invalid_dates
				));
			}
		}

		public function show()
		{
			$id = Sanitizer::get_var('id', 'int');

			if (!$id)
			{
				phpgw::no_access('booking', lang('missing id'));
			}

			$this->send_reservation_sms($id, 'allocation');

			$allocation = $this->bo->read_single($id);

			if(!$allocation)
			{
				phpgw::no_access('booking', lang('missing entry. Id %1 is invalid', $id));
			}

			$allocation['allocations_link'] = self::link(array('menuaction' => 'booking.uiallocation.index'));
			$allocation['delete_link'] = self::link(array('menuaction' => 'booking.uiallocation.delete',
					'id' => $allocation['id'], 'from_' => $allocation['from_'], 'to_' => $allocation['to_'],
					'resource' => $allocation['resource']));
			$allocation['edit_link'] = self::link(array('menuaction' => 'booking.uiallocation.edit',
					'id' => $allocation['id']));
			$allocation['application_link'] = self::link(array('menuaction' => 'booking.uiapplication.show',
					'id' => $allocation['application_id']));

			$tabs = array();
			$tabs['generic'] = array('label' => lang('Allocations'), 'link' => '#allocations');
			$active_tab = 'generic';

			$resource_ids = '';
			foreach ($allocation['resources'] as $res)
			{
				$resource_ids = $resource_ids . '&filter_id[]=' . $res;
			}
			$allocation['resource_ids'] = $resource_ids;
			$allocation['resources_json'] = json_encode(array_map('intval', $allocation['resources']));
			$allocation['tabs'] = phpgwapi_jquery::tabview_generate($tabs, $active_tab);
			$config = CreateObject('phpgwapi.config', 'booking')->read();
			self::add_template_file('purchase_order_summary');

			if (!empty($config['activate_application_articles']))
			{
				if (!empty($allocation['completed']))
				{
					$allocation['completed_order_summary'] = 1;
					$this->add_completed_order_summary($allocation);
				}
				else
				{
					self::add_javascript('bookingfrontend', 'base', 'purchase_order_show.js');
				}
			}
			if (empty($allocation['completed']) && !empty($allocation['application_id']))
			{
				self::add_javascript('booking', 'base', 'hospitality_order_show.js');
			}

			self::render_template_xsl('allocation', array(
				'allocation' => $allocation,
				'config'	 => $config
			));
		}

		private function add_completed_order_summary(&$allocation)
		{
			$article_bo = createObject('booking.boarticle_mapping');
			$purchase_order = $this->sopurchase_order->get_purchase_order(
				(int)($allocation['application_id'] ?? 0), 'allocation', $allocation['id']
			);
			$allocation['articles'] = $article_bo->completed_reservation_articles(
				$article_bo->get_articles($allocation['resources']), $purchase_order['lines'] ?? array()
			);
			$allocation['article_total'] = number_format(array_sum(array_column($allocation['articles'], 'selected_sum')), 2, '.', '');
		}

		public function info()
		{
			$allocation = $this->bo->read_single(Sanitizer::get_var('id', 'int'));
			$resources = $this->resource_bo->so->read(array('filters' => array('id' => $allocation['resources']),
				'sort' => 'name','results' => -1));
			$allocation['resources'] = $resources['results'];
			$res_names = array();
			foreach ($allocation['resources'] as $res)
			{
				$res_names[] = $res['name'];
			}

			$allocation['resource'] = Sanitizer::get_var('resource');
			$allocation['application_link'] = self::link(array('menuaction' => 'booking.uiapplication.show',
					'id' => $allocation['application_id']));
			$allocation['resource_info'] = join(', ', $res_names);
			$allocation['building_link'] = self::link(array('menuaction' => 'booking.uibuilding.show',
					'id' => $allocation['building_id']));
			$allocation['org_link'] = self::link(array('menuaction' => 'booking.uiorganization.show',
					'id' => $allocation['organization_id']));
			$allocation['delete_link'] = self::link(array('menuaction' => 'booking.uiallocation.delete',
					'id' => $allocation['id'], 'from_' => $allocation['from_'], 'to_' => $allocation['to_'],
					'resource' => $allocation['resource']));
			$allocation['add_link'] = self::link(array('menuaction' => 'booking.uibooking.add',
					'allocation_id' => $allocation['id'], 'from_' => $allocation['from_'], 'to_' => $allocation['to_'],
					'resource' => $allocation['resource']));
			$allocation['when'] = pretty_timestamp($allocation['from_']) . ' - ' . pretty_timestamp($allocation['to_']);
			self::render_template_xsl('allocation_info', array('allocation' => $allocation));
			phpgwapi_xslttemplates::getInstance()->set_output('wml'); // Evil hack to disable page chrome
		}

		/**
		 * Get detailed information about conflicting bookings/events/blocks for a time slot
		 * Uses the new get_collision_details method for exact results
		 */
		private function get_conflict_details($resources, $from_, $to_)
		{
			$conflicts = array();

			if (empty($resources) || !is_array($resources)) {
				return $conflicts;
			}

			// Use the application so object which has the get_collision_details method
			$application_so = createObject('booking.soapplication');
			$collision_details = $application_so->get_collision_details($resources, $from_, $to_);

			foreach ($collision_details as $detail) {
				$conflict = array(
					'name' => $detail['name'],
					'type' => $detail['type'],
					'link' => ''
				);

				// Generate appropriate links based on conflict type
				switch ($detail['type']) {
					case 'allocation':
						$conflict['link'] = self::link(array(
							'menuaction' => 'booking.uiallocation.edit',
							'id' => $detail['id']
						));
						break;
					case 'booking':
						$conflict['link'] = self::link(array(
							'menuaction' => 'booking.uibooking.edit',
							'id' => $detail['id']
						));
						break;
					case 'event':
						$conflict['link'] = self::link(array(
							'menuaction' => 'booking.uievent.edit',
							'id' => $detail['id']
						));
						break;
				}

				$conflicts[] = $conflict;
			}

			return $conflicts;
		}

		private static function deadlineToSeconds(int $value, ?string $unit): int
		{
			if (!$value || !$unit) return 0;
			switch ($unit) {
				case 'hours': return $value * 3600;
				case 'days': return $value * 86400;
				case 'weeks': return $value * 604800;
				default: return 0;
			}
		}
	}