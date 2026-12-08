<xsl:template xmlns:php="http://php.net/xsl" match="data">
	<div class="content">
		<form method="get" action="{filter_action}" class="pure-form">
			<input type="hidden" name="menuaction" value="booking.uiapplication.bulk_assign"/>
			<label for="bulk-from"><xsl:value-of select="php:function('lang', 'from')"/></label>
			<select id="bulk-from" name="from">
				<option value=""><xsl:value-of select="php:function('lang', 'Select')"/></option>
				<xsl:for-each select="from_users/user">
					<option value="{id}">
						<xsl:if test="selected = 1"><xsl:attribute name="selected">selected</xsl:attribute></xsl:if>
						<xsl:value-of select="name"/>
					</option>
				</xsl:for-each>
			</select>
			<button type="submit" class="pure-button"><xsl:value-of select="php:function('lang', 'show')"/></button>
		</form>

		<xsl:if test="from != 0">
			<form method="post" action="{form_action}" id="bulk-assign-form" class="pure-form">
				<input type="hidden" name="from" value="{from}"/>
				<input type="hidden" name="token" value="{token}"/>
				<input type="hidden" name="application_ids" id="bulk-application-ids"/>
				<p><xsl:value-of select="selection_help"/></p>
				<p>
					<label for="bulk-to"><xsl:value-of select="php:function('lang', 'to')"/></label>
					<select id="bulk-to" name="to" required="required">
						<option value=""><xsl:value-of select="php:function('lang', 'Select')"/></option>
						<xsl:for-each select="target_users/user">
							<option value="{id}"><xsl:value-of select="name"/></option>
						</xsl:for-each>
					</select>
					<span id="bulk-to-error" role="alert" hidden="hidden"></span>
				</p>
				<p>
					<button type="button" class="pure-button" id="bulk-select-all"><xsl:value-of select="php:function('lang', 'select all')"/></button>
					<button type="button" class="pure-button" id="bulk-select-none"><xsl:value-of select="php:function('lang', 'select none')"/></button>
				</p>
				<div style="overflow-x: auto">
					<table class="pure-table pure-table-striped">
						<thead><tr>
							<th><xsl:value-of select="php:function('lang', 'select')"/></th>
							<th><xsl:value-of select="php:function('lang', 'ID')"/></th>
							<th><xsl:value-of select="php:function('lang', 'name')"/></th>
							<th><xsl:value-of select="php:function('lang', 'Building')"/></th>
							<th><xsl:value-of select="php:function('lang', 'Status')"/></th>
							<th><xsl:value-of select="php:function('lang', 'parent id')"/></th>
						</tr></thead>
						<tbody>
							<xsl:for-each select="applications/application">
								<tr>
									<td><input type="checkbox" class="bulk-application" value="{id}" aria-label="{id}"/></td>
									<td><a href="{link}" target="_blank" rel="noopener"><xsl:value-of select="id"/></a></td>
									<td><xsl:value-of select="name"/></td>
									<td><xsl:value-of select="building_name"/></td>
									<td><xsl:value-of select="status"/></td>
									<td><xsl:value-of select="parent_id"/></td>
								</tr>
							</xsl:for-each>
						</tbody>
					</table>
				</div>
				<p><button type="submit" class="pure-button pure-button-primary"><xsl:value-of select="php:function('lang', 'save')"/></button></p>
			</form>
		</xsl:if>
	</div>
</xsl:template>
