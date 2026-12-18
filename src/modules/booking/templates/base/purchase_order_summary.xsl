<xsl:template name="purchase_order_summary" xmlns:php="http://php.net/xsl">
	<xsl:param name="reservation"/>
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
					<xsl:when test="$reservation/articles">
						<xsl:for-each select="$reservation/articles">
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
			<xsl:if test="$reservation/articles"><tfoot><tr>
				<td colspan="5"><xsl:value-of select="php:function('lang', 'Sum')"/>:</td>
				<td id="sum_price_table" style="text-align:right;"><xsl:value-of select="$reservation/article_total"/></td>
			</tr></tfoot></xsl:if>
		</table>
	</div>
</xsl:template>
