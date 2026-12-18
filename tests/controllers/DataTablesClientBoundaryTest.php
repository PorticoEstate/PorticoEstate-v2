<?php

namespace Tests\Controllers
{
	require_once __DIR__ . '/../../vendor/autoload.php';

	use PHPUnit\Framework\TestCase;

	class DataTablesClientBoundaryTest extends TestCase
	{
		public function testPaginatedInlineTemplatesLoadTranslationsBeforeRendering(): void
		{
			$templates = array(
				'activitycalendar/templates/base/dashboard.xsl',
				'admin/templates/base/groups.xsl',
				'frontend/templates/base/frontend.xsl',
				'addressbook/templates/base/catalog_addr_type.xsl',
				'addressbook/templates/base/catalog_comm_descr.xsl',
				'addressbook/templates/base/catalog_comm_type.xsl',
				'addressbook/templates/base/catalog_note_type.xsl',
				'addressbook/templates/base/fields.xsl',
				'addressbook/templates/base/organizations.xsl',
				'addressbook/templates/base/persons.xsl',
				'property/templates/base/external_communication.xsl',
				'property/templates/base/report.xsl',
				'property/templates/base/wo_hour.xsl',
				'property/templates/base/invoice2.xsl',
				'property/templates/bootstrap/invoice2.xsl',
				'rental/templates/base/price_item.xsl'
			);

			foreach ($templates as $template)
			{
				$contents = file_get_contents(__DIR__ . '/../../src/modules/' . $template);
				$document = new \DOMDocument();
				$this->assertTrue($document->loadXML(
					'<xsl:stylesheet version="1.0"'
					. ' xmlns:xsl="http://www.w3.org/1999/XSL/Transform"'
					. ' xmlns:php="http://php.net/xsl"'
					. ' xmlns:phpgw="http://www.phpgroupware.org"'
					. ' xmlns:func="http://exslt.org/functions">'
					. $contents . '</xsl:stylesheet>',
					LIBXML_NONET
				), $template);
				$xpath = new \DOMXPath($document);
				$first = $xpath->query('//xsl:template[@match="data"]/*[1]')->item(0);
				$this->assertInstanceOf(\DOMElement::class, $first, $template);
				$this->assertSame('call-template', $first->localName, $template);
				$this->assertSame('jquery_phpgw_i18n', $first->getAttribute('name'), $template);
			}
		}

		public function testApplicationScriptsDoNotRetrieveTablesWithLegacyJqueryApi(): void
		{
			$paths = glob(
				__DIR__ . '/../../src/modules/*/js/{base,jquery,activitycalendar}/*.js',
				GLOB_BRACE
			);

			$this->assertNotEmpty($paths);
			foreach ($paths as $path)
			{
				if (str_ends_with($path, '.min.js'))
				{
					continue;
				}

				$contents = file_get_contents($path);
				$this->assertIsString($contents);
				$this->assertDoesNotMatchRegularExpression(
					'/\.\s*dataTable\s*\(\s*\)/',
					$contents,
					"Use new DataTable(selector) to retrieve the table API in {$path}"
				);
			}
		}
	}
}
