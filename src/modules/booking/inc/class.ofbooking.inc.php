<?php

	/**
	 * Custom object factory
	 *
	 * @package phpgroupware
	 * @subpackage booking
	 */
	class booking_ofbooking extends phpgwapi_object_factory
	{

		/**
		 * Instantiate a class
		 *
		 * @return object the instantiated class
		 */
		public static function createObject($class,
			$p1='_UNDEF_',$p2='_UNDEF_',$p3='_UNDEF_',$p4='_UNDEF_',
			$p5='_UNDEF_',$p6='_UNDEF_',$p7='_UNDEF_',$p8='_UNDEF_',
			$p9='_UNDEF_',$p10='_UNDEF_',$p11='_UNDEF_',$p12='_UNDEF_',
			$p13='_UNDEF_',$p14='_UNDEF_',$p15='_UNDEF_',$p16='_UNDEF_')
		{
			return call_user_func_array(array('phpgwapi_object_factory', 'createObject'), func_get_args());
		}
	}