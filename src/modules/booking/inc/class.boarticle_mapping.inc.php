<?php
	/**
	 * phpGroupWare
	 *
	 * @author Sigurd Nes <sigurdne@online.no>
	 * @copyright Copyright (C) 2016 Free Software Foundation http://www.fsf.org/
	 * @license http://www.gnu.org/licenses/gpl.html GNU General Public License v2 or later
	 * @internal
	 * @package booking
	 * @subpackage article
	 * @version $Id:$
	 */

	/*
	   This program is free software: you can redistribute it and/or modify
	   it under the terms of the GNU General Public License as published by
	   the Free Software Foundation, either version 2 of the License, or
	   (at your option) any later version.

	   This program is distributed in the hope that it will be useful,
	   but WITHOUT ANY WARRANTY; without even the implied warranty of
	   MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
	   GNU Lesser General Public License for more details.

	   You should have received a copy of the GNU General Public License
	   along with this program.  If not, see <http://www.gnu.org/licenses/>.
	 */

	phpgw::import_class('phpgwapi.bocommon');
	phpgw::import_class('booking.soarticle_mapping');

	include_class('booking', 'article_mapping', 'inc/model/');

	class booking_boarticle_mapping extends phpgwapi_bocommon
	{
		protected static
			$bo;

		public function __construct()
		{
			parent::__construct();
			$this->fields = booking_article_mapping::get_fields();
			$this->acl_location = booking_article_mapping::acl_location;
		}

		/**
		 * Implementing classes must return an instance of itself.
		 *
		 * @return the class instance.
		 */
		public static function get_instance()
		{
			if (self::$bo == null)
			{
				self::$bo = new booking_boarticle_mapping();
			}
			return self::$bo;
		}

		public function store($object)
		{
			$this->store_pre_commit($object);
			$ret = booking_soarticle_mapping::get_instance()->store($object);
			$this->store_post_commit($object);
			return $ret;
		}

		public function read($params)
		{
			$values =  booking_soarticle_mapping::get_instance()->read($params);
	//		$status_text = booking_article_mapping::get_status_list();
			foreach ($values['results'] as &$entry)
			{
	//				$entry['status'] = $status_text[$entry['status']];
					$entry['created'] = $this->phpgwapi_common->show_date($entry['created']);
					$entry['modified'] = $this->phpgwapi_common->show_date($entry['modified']);
			}
			return $values;
		}

		public function read_single($id, $return_object = true, $relaxe_acl = true)
		{
			if ($id)
			{
				$values = booking_soarticle_mapping::get_instance()->read_single($id, $return_object, $relaxe_acl);

				if($values->get_field('article_cat_id') == 1)//Resource
				{
					$building = booking_soarticle_mapping::get_instance()->get_building($values->get_field('article_id'));
					$values->set_field('building_id', $building['id']);
					$values->set_field('building_name', $building['name']);
				}
			}
			else
			{
				$values = new booking_article_mapping();
			}

			return $values;
		}

		public function get_mapped_services( )
		{
			return booking_soarticle_mapping::get_instance()->get_mapped_services();
		}

		public function get_pricing( $id , $filter_active = false )
		{
			return booking_soarticle_mapping::get_instance()->get_pricing($id, $filter_active );
		}

		public function get_tax_percentages()
		{
			return booking_soarticle_mapping::get_instance()->get_tax_percentages();
		}

		public function get_reserved_resources( $building_id )
		{
			return booking_soarticle_mapping::get_instance()->get_reserved_resources($building_id);
		}
		public function get_articles($resources)
		{
			return booking_soarticle_mapping::get_instance()->get_articles($resources);
		}

		public function completed_reservation_articles(array $articles, array $lines)
		{
			$mapped = array();
			foreach ($articles as $article)
			{
				$mapped[(int)$article['id'] . '_' . (int)($article['parent_mapping_id'] ?? 0)] = $article;
			}
			$rows = array();
			$hospitality = array();
			foreach ($lines as $line)
			{
				$key = (int)$line['article_mapping_id'] . '_' . (int)$line['parent_mapping_id'];
				$article = $mapped[$key] ?? array(
					'id' => $line['article_mapping_id'],
					'parent_mapping_id' => 'hospitality',
					'name' => '- ' . $line['name'],
					'unit' => $line['unit']
				);
				$article['line_id'] = $line['line_id'];
				$article['order_id'] = $line['order_id'];
				$article['parent_mapping_id'] = $line['parent_mapping_id'];
				$article['selected_quantity'] = $line['quantity'];
				$article['selected_sum'] = number_format($line['amount'] + $line['tax'], 2, '.', '');
				$article['unit_price'] = number_format($line['unit_price'], 2, '.', '');
				$article['ex_tax_price'] = $article['unit_price'];
				$article['tax_code'] = $line['tax_code'];
				$article['tax_percent'] = $line['tax_percent'];
				$article['tax'] = number_format($line['unit_price'] * $line['tax_percent'] / 100, 2, '.', '');
				$article['price'] = number_format($line['unit_price'] + (float)$article['tax'], 2, '.', '');
				$article['lang_unit'] = lang($article['unit']);
				$article['mandatory'] = isset($article['resource_id']) ? 1 : '';
				$article['selected_article_quantity'] = "{$line['article_mapping_id']}_{$line['quantity']}_{$line['tax_code']}_{$article['unit_price']}_{$line['parent_mapping_id']}_{$line['line_id']}";
				if (isset($mapped[$key]))
				{
					$rows[] = $article;
				}
				else
				{
					$hospitality[] = $article;
				}
			}
			if ($hospitality)
			{
				$rows[] = array(
					'id' => 'hospitality', 'name' => lang('hospitality'), 'line_id' => '',
					'parent_mapping_id' => '', 'unit' => '', 'lang_unit' => '',
					'tax_code' => '', 'tax_percent' => '', 'ex_tax_price' => '', 'tax' => '',
					'selected_quantity' => '', 'selected_sum' => '', 'selected_article_quantity' => '',
					'mandatory' => '', 'order_parent_mapping_id' => ''
				);
				$rows = array_merge($rows, $hospitality);
			}
			return $rows;
		}

	}