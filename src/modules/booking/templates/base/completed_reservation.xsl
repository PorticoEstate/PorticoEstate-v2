<func:function name="phpgw:conditional">
	<xsl:param name="test"/>
	<xsl:param name="true"/>
	<xsl:param name="false"/>
	<func:result>
		<xsl:choose>
			<xsl:when test="$test">
				<xsl:value-of select="$true"/>
			</xsl:when>
			<xsl:otherwise>
				<xsl:value-of select="$false"/>
			</xsl:otherwise>
		</xsl:choose>
	</func:result>
</func:function>
<xsl:template match="data" xmlns:php="http://php.net/xsl">
	<div id='form' class="pure-form pure-form-aligned" name="form">
		<input type="hidden" name="tab" value=""/>
		<div id="tab-content">
			<xsl:value-of disable-output-escaping="yes" select="reservation/tabs"/>
			<div id="completed_reservation" class="booking-container">
				<field>
					<h1>
						<xsl:value-of select="php:function('lang', string(reservation/reservation_type))"/> #<xsl:value-of select="reservation/reservation_id"/>
					</h1>
					<h2>
						<xsl:value-of select="php:function('lang', 'reservation')"/> #<xsl:value-of select="reservation/id"/>
					</h2>

					<xsl:if test="config/activate_application_articles != '' and config/activate_application_articles != '0'">
						<div class="pure-control-group">
							<label>
								<xsl:value-of select="php:function('lang', 'Articles')" />
							</label>
							<div id="articles_container" class="pure-custom" style="max-width:100%; overflow-x:auto;">
								<table width="100%">
									<xsl:attribute name="class">
										<xsl:choose>
											<xsl:when test="php:function('get_phpgw_info', 'user|preferences|common|template_set') = 'bootstrap'">table table-bordered table-hover table-sm</xsl:when>
											<xsl:otherwise>pure-table pure-table-bordered</xsl:otherwise>
										</xsl:choose>
									</xsl:attribute>
									<thead><tr>
										<th><xsl:value-of select="php:function('lang', 'article')"/></th>
										<th><xsl:value-of select="php:function('lang', 'unit')"/></th>
										<th><xsl:value-of select="php:function('lang', 'unit cost')"/></th>
										<th><xsl:value-of select="php:function('lang', 'tax')"/></th>
										<th><xsl:value-of select="php:function('lang', 'quantity')"/></th>
										<th><xsl:value-of select="php:function('lang', 'Sum')"/></th>
									</tr></thead>
									<tbody>
										<xsl:choose>
											<xsl:when test="reservation/articles">
												<xsl:for-each select="reservation/articles">
													<tr>
														<xsl:if test="mandatory = 1 or id = 'hospitality'">
															<xsl:attribute name="class">completed-article-parent</xsl:attribute>
														</xsl:if>
														<td class="completed-article-name"><xsl:value-of select="name"/></td>
														<td style="text-align:center;"><xsl:value-of select="lang_unit"/></td>
														<td style="text-align:right;"><xsl:value-of select="ex_tax_price"/></td>
														<td style="text-align:right;"><xsl:value-of select="tax"/></td>
														<td style="text-align:right;"><xsl:value-of select="selected_quantity"/></td>
														<td class="selected_sum" style="text-align:right;"><xsl:value-of select="selected_sum"/></td>
													</tr>
												</xsl:for-each>
											</xsl:when>
											<xsl:otherwise><tr><td colspan="6"><xsl:value-of select="php:function('lang', 'no_results')"/></td></tr></xsl:otherwise>
										</xsl:choose>
									</tbody>
									<xsl:if test="reservation/articles"><tfoot><tr>
										<td colspan="5"><xsl:value-of select="php:function('lang', 'Sum')"/>:</td>
										<td id="sum_price_table" style="text-align:right;"><xsl:value-of select="reservation/article_total"/></td>
									</tr></tfoot></xsl:if>
								</table>
							</div>
						</div>
					</xsl:if>
					<xsl:if test="(not(config/activate_application_articles) or config/activate_application_articles = '' or config/activate_application_articles = '0') and reservation/application_id &gt; 0">
						<div class="pure-control-group">
							<label for="hospitality_orders_container">
								<xsl:value-of select="php:function('lang', 'hospitality_orders')" />
							</label>
							<div id="hospitality_orders_container" class="pure-custom" style="display:inline-block;"></div>
						</div>
					</xsl:if>
					<div class="pure-control-group">
						<label>
							<xsl:value-of select="php:function('lang', 'Cost')" />
						</label>
						<span>
							<xsl:value-of select="reservation/cost"/>
						</span>
					</div>
					<div class="pure-control-group">
						<label>
							<xsl:value-of select="php:function('lang', 'Customer Type')" />
						</label>
						<span>
							<xsl:value-of select="php:function('lang', string(reservation/customer_type))"/>
						</span>
					</div>
					<div class="pure-control-group">
						<xsl:copy-of select="phpgw:booking_customer_identifier_show(reservation, 'Customer ID')"/>
					</div>
					<div class="pure-control-group">
						<label>
							<xsl:value-of select="php:function('lang', 'From')" />
						</label>
						<span>
							<xsl:value-of select="reservation/from_"/>
						</span>
					</div>
					<div class="pure-control-group">
						<label>
							<xsl:value-of select="php:function('lang', 'To')" />
						</label>
						<span>
							<xsl:value-of select="reservation/to_"/>
						</span>
					</div>
					<div class="pure-control-group">
						<label>
							<xsl:value-of select="php:function('lang', 'Exported')" />
						</label>
						<xsl:if test="reservation/exported_link">
							<a href="{reservation/exported_link}">
								<xsl:value-of select="reservation/exported"/>
							</a>
						</xsl:if>
						<xsl:if test="not(reservation/exported_link)">
							<span>
								<xsl:value-of select="reservation/exported"/>
							</span>
						</xsl:if>
					</div>
					<div class="pure-control-group">
						<label>
							<xsl:value-of select="php:function('lang', 'Export File')" />
						</label>
						<xsl:if test="reservation/export_file_id/href">
							<a href="{reservation/export_file_id/href}">
								<xsl:value-of select="reservation/export_file_id/label"/>
							</a>
						</xsl:if>
						<xsl:if test="not(reservation/export_file_id/href)">
							<span>
								<xsl:value-of select="reservation/export_file_id/label"/>
							</span>
						</xsl:if>
					</div>
					<div class="pure-control-group">
						<label>
							<xsl:value-of select="php:function('lang', 'Order id')" />
						</label>
						<span>
							<xsl:value-of select="reservation/invoice_file_order_id"/>
						</span>
					</div>
					<div class="pure-control-group">
						<label>
							<xsl:value-of select="php:function('lang', 'Season')" />
						</label>
						<xsl:choose>
							<xsl:when test="reservation/season_name">
								<a href="{reservation/season_link}">
									<xsl:value-of select="reservation/season_name"/>
								</a>
							</xsl:when>
							<xsl:otherwise>
								<span>
									<xsl:value-of select="php:function('lang', 'N/A')" />
								</span>
							</xsl:otherwise>
						</xsl:choose>
					</div>
					<div class="pure-control-group">
						<label>
							<xsl:value-of select="php:function('lang', 'Organization')" />
						</label>
						<xsl:choose>
							<xsl:when test="reservation/organization_name">
								<a href="{reservation/organization_link}">
									<xsl:value-of select="reservation/organization_name"/>
								</a>
							</xsl:when>
							<xsl:otherwise>
								<span>
									<xsl:value-of select="php:function('lang', 'N/A')" />
								</span>
							</xsl:otherwise>
						</xsl:choose>
					</div>
					<div class="pure-control-group">
						<label>
							<xsl:value-of select="php:function('lang', 'Article Description')" />
						</label>
						<div class="description" style="display:inline-block;max-width:80%;">
							<xsl:value-of select="reservation/article_description" disable-output-escaping="yes"/>
						</div>
					</div>
					<div class="pure-control-group">
						<label>
							<xsl:value-of select="php:function('lang', 'Description')" />
						</label>
						<div class="description" style="display:inline-block;max-width:80%;">
							<xsl:value-of select="reservation/description" disable-output-escaping="yes"/>
						</div>
					</div>
				</field>
			</div>
		</div>
	</div>
	<div class="form-buttons">
		<xsl:if test="not(reservation/export_file_id/href)">
			<xsl:if test="show_edit_button = 1">
				<button onclick="window.location.href='{reservation/edit_link}'" class="pure-button pure-button-primary">
					<xsl:value-of select="php:function('lang', 'Edit')" />
				</button>
			</xsl:if>
		</xsl:if>
		<button onclick='window.location.href="{reservation/reservation_link}"' class="pure-button pure-button-primary">
			<xsl:value-of select="php:function('ucfirst', php:function('lang', string(reservation/reservation_type)))" />
		</button>
		<!-- TODO: Add application_link where necessary -->
		<button onclick='window.location.href="{reservation/application_link}"' disabled="1" class="pure-button pure-button-primary">
			<xsl:value-of select="php:function('lang', 'Application')" />
		</button>
		<input type="button" class="pure-button pure-button-primary" name="cancel">
			<xsl:attribute name="onclick">window.location.href="<xsl:value-of select="reservation/cancel_link"/>"</xsl:attribute>
			<xsl:attribute name="value">
				<xsl:value-of select="php:function('lang', 'Cancel')" />
			</xsl:attribute>
		</input>
	</div>
	<script type="text/javascript">
		var template_set = '<xsl:value-of select="php:function('get_phpgw_info', 'user|preferences|common|template_set')" />';
		var reservation_type = '<xsl:value-of select="reservation/reservation_type"/>';
		var reservation_id = '<xsl:value-of select="reservation/reservation_id"/>';
		var application_id = '<xsl:value-of select="reservation/application_id"/>';
		var initialSelection = <xsl:value-of select="reservation/resources_json"/>;
		var lang = <xsl:value-of select="php:function('js_lang', 'Name', 'Resource Type', 'phone', 'email', 'quantity', 'from', 'to', 'tax', 'tax code', 'percent', 'article', 'unit', 'unit cost', 'Selected', 'Sum', 'Unable to calculate hospitality cost')"/>;
	</script>
</xsl:template>
