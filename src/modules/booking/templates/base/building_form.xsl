<xsl:template match="data" xmlns:php="http://php.net/xsl">
	<xsl:call-template name="msgbox"/>
	<form action="" method="POST" id='form' class="pure-form pure-form-aligned" name="form">
		<input type="hidden" name="tab" value=""/>
		<div id="tab-content">
			<xsl:value-of disable-output-escaping="yes" select="building/tabs"/>
			<div id="building_form" class="booking-container">
				<div class="pure-control-group">
					<label for="field_location_code_name">
						<xsl:value-of select="php:function('lang', 'Location Code')" />
					</label>
					<input id="field_location_code" name="location_code" type="hidden" value="{building/location_code}"/>
					<input id="field_location_code_name" name="location_code_name" type="text" value="{building/location_code}" class="pure-input-3-4" >
						<xsl:attribute name="data-validation">
							<xsl:text>required</xsl:text>
						</xsl:attribute>
						<xsl:attribute name="data-validation-error-msg">
							<xsl:value-of select="php:function('lang', 'Location Code')" />
						</xsl:attribute>
					</input>
				</div>
				<div class="pure-control-group">
					<label for="field_building_name">
						<xsl:value-of select="php:function('lang', 'Building Name')" />
					</label>
					<input id="field_building_name" name="name" type="text" value="{building/name}" class="pure-input-3-4" >
						<xsl:attribute name="data-validation">
							<xsl:text>required</xsl:text>
						</xsl:attribute>
						<xsl:attribute name="data-validation-error-msg">
							<xsl:value-of select="php:function('lang', 'Building Name')"/>
						</xsl:attribute>
					</input>
				</div>
				<div class="pure-control-group">
					<label for="field_street">
						<xsl:value-of select="php:function('lang', 'Street')"/>
					</label>
					<input id="field_street" name="street" type="text" value="{building/street}" class="pure-input-3-4" >
						<xsl:attribute name="data-validation">
							<xsl:text>required</xsl:text>
						</xsl:attribute>
						<xsl:attribute name="data-validation-error-msg">
							<xsl:value-of select="php:function('lang', 'Street')"/>
						</xsl:attribute>
					</input>
				</div>
				<div class="pure-control-group">
					<label for="field_district">
						<xsl:value-of select="php:function('lang', 'District')"/>
					</label>
					<input type="text" name="district" id="field_district" value="{building/district}" class="pure-input-3-4" >
						<xsl:attribute name="data-validation">
							<xsl:text>required</xsl:text>
						</xsl:attribute>
						<xsl:attribute name="data-validation-error-msg">
							<xsl:value-of select="php:function('lang', 'District')"/>
						</xsl:attribute>
					</input>
				</div>
				<div class="pure-control-group">
					<label>
						<xsl:value-of select="php:function('lang', 'Activity')" />
					</label>
					<select id="field_activity_id" name="activity_id" class="pure-input-3-4" >
						<xsl:attribute name="data-validation">
							<xsl:text>required</xsl:text>
						</xsl:attribute>
						<xsl:attribute name="data-validation-error-msg">
							<xsl:value-of select="php:function('lang', 'Activity')"/>
						</xsl:attribute>
						<option value="">
							<xsl:value-of select="php:function('lang', 'select')" />
						</option>
						<xsl:for-each select="activitydata">
							<option value="{id}">
								<xsl:if test="activity_id=id">
									<xsl:attribute name="selected">selected</xsl:attribute>
								</xsl:if>
								<xsl:value-of select="name" />
							</option>
						</xsl:for-each>
					</select>
				</div>
				<xsl:if test="not(new_form)">
					<div class="pure-control-group">
						<label for="field_cadastral_type"><xsl:value-of select="php:function('lang', 'Cadastral type')" /></label>
						<select id="field_cadastral_type" name="cadastral_type" class="pure-input-3-4">
							<option value=""></option>
							<option value="BUILDING">
								<xsl:if test="building/cadastral_reference/cadastral_type='BUILDING'"><xsl:attribute name="selected">selected</xsl:attribute></xsl:if>
								<xsl:value-of select="php:function('lang', 'Building')" />
							</option>
							<option value="FACILITY">
								<xsl:if test="building/cadastral_reference/cadastral_type='FACILITY'"><xsl:attribute name="selected">selected</xsl:attribute></xsl:if>
								<xsl:value-of select="php:function('lang', 'Facility')" />
							</option>
						</select>
					</div>
					<div class="pure-control-group">
						<label for="field_municipality_id"><xsl:value-of select="php:function('lang', 'Municipality ID')" /></label>
						<input id="field_municipality_id" name="municipality_id" type="number" value="{building/cadastral_reference/municipality_id}" class="pure-input-3-4" />
					</div>
					<div class="pure-control-group">
						<label for="field_building_number"><xsl:value-of select="php:function('lang', 'Building number')" /></label>
						<input id="field_building_number" name="building_number" type="number" value="{building/cadastral_reference/building_number}" class="pure-input-3-4" />
					</div>
					<div class="pure-control-group">
						<label for="field_gnr"><xsl:value-of select="php:function('lang', 'Gnr')" /></label>
						<input id="field_gnr" name="gnr" type="number" value="{building/cadastral_reference/gnr}" class="pure-input-3-4" />
					</div>
					<div class="pure-control-group">
						<label for="field_bnr"><xsl:value-of select="php:function('lang', 'Bnr')" /></label>
						<input id="field_bnr" name="bnr" type="number" value="{building/cadastral_reference/bnr}" class="pure-input-3-4" />
					</div>
					<div class="pure-control-group">
						<label for="field_fnr"><xsl:value-of select="php:function('lang', 'Fnr')" /></label>
						<input id="field_fnr" name="fnr" type="number" value="{building/cadastral_reference/fnr}" class="pure-input-3-4" />
					</div>
					<div class="pure-control-group">
						<label for="field_snr"><xsl:value-of select="php:function('lang', 'Snr')" /></label>
						<input id="field_snr" name="snr" type="number" value="{building/cadastral_reference/snr}" class="pure-input-3-4" />
					</div>
				</xsl:if>
				<div class="pure-control-group">
					<label for="field_phone">
						<xsl:value-of select="php:function('lang', 'Telephone')" />
					</label>
					<input id="field_phone" name="phone" type="text" value="{building/phone}" class="pure-input-3-4" >
					</input>
				</div>
				<div class="pure-control-group">
					<label for="field_email">
						<xsl:value-of select="php:function('lang', 'Email')" />
					</label>
					<input id="field_email" name="email" type="text" value="{building/email}" data-validation="email" class="pure-input-3-4" >
						<xsl:attribute name="data-validation-optional">
							<xsl:text>true</xsl:text>
						</xsl:attribute>
						<xsl:attribute name="data-validation-error-msg">
							<xsl:value-of select="php:function('lang', 'Please enter a valid email')" />
						</xsl:attribute>
					</input>
				</div>
				<div class="pure-control-group">
					<label for="field_homepage">
						<xsl:value-of select="php:function('lang', 'Homepage')" />
					</label>
					<input id="field_homepage" name="homepage" type="text" value="{building/homepage}" class="pure-input-3-4" >
						<xsl:attribute name="data-validation">
							<xsl:text>required</xsl:text>
						</xsl:attribute>
						<xsl:attribute name="data-validation-error-msg">
							<xsl:value-of select="php:function('lang', 'Homepage')"/>
						</xsl:attribute>
					</input>
				</div>

				<div class="pure-control-group">
					<label for="field_zip_code">
						<xsl:value-of select="php:function('lang', 'Zip code')"/>
					</label>
					<input type="text" name="zip_code" id="field_zip_code" value="{building/zip_code}" class="pure-input-3-4" />
				</div>
				<div class="pure-control-group">
					<label for="field_city">
						<xsl:value-of select="php:function('lang', 'Postal City')"/>
					</label>
					<input type="text" name="city" id="field_city" value="{building/city}" class="pure-input-3-4" />
				</div>

				<xsl:if test="not(new_form)">
					<div class="pure-control-group">
						<label for="field_active">
							<xsl:value-of select="php:function('lang', 'Active')"/>
						</label>
						<select id="field_active" name="active" class="pure-input-3-4" >
							<option value="1">
								<xsl:if test="building/active=1">
									<xsl:attribute name="selected">checked</xsl:attribute>
								</xsl:if>
								<xsl:value-of select="php:function('lang', 'Active')"/>
							</option>
							<option value="0">
								<xsl:if test="building/active=0">
									<xsl:attribute name="selected">checked</xsl:attribute>
								</xsl:if>
								<xsl:value-of select="php:function('lang', 'Inactive')"/>
							</option>
						</select>
					</div>
				</xsl:if>
				<div class="pure-control-group">
					<label for="field_tilsyn_name">
						<xsl:value-of select="php:function('lang', 'Tilsynsvakt name')" />
					</label>
					<input id="field_tilsyn_name" name="tilsyn_name" type="text" value="{building/tilsyn_name}" class="pure-input-3-4" />
				</div>
				<div class="pure-control-group">
					<label for="field_tilsyn_phone">
						<xsl:value-of select="php:function('lang', 'Tilsynsvakt telephone')" />
					</label>
					<input id="field_tilsyn_phone" name="tilsyn_phone" type="text" value="{building/tilsyn_phone}" class="pure-input-3-4" />
				</div>
				<div class="pure-control-group">
					<label for="field_tilsyn_email">
						<xsl:value-of select="php:function('lang', 'Tilsynsvakt email')" />
					</label>
					<input id="field_tilsyn_email" name="tilsyn_email" type="text" value="{building/tilsyn_email}" class="pure-input-3-4" />
				</div>
				<div class="pure-control-group">
					<label for="field_tilsyn_name2">
						<xsl:value-of select="php:function('lang', 'Tilsynsvakt name')" />
					</label>
					<input id="field_tilsyn_name2" name="tilsyn_name2" type="text" value="{building/tilsyn_name2}" class="pure-input-3-4" />
				</div>
				<div class="pure-control-group">
					<label for="field_tilsyn_phone2">
						<xsl:value-of select="php:function('lang', 'Tilsynsvakt telephone')" />
					</label>
					<input id="field_tilsyn_phone2" name="tilsyn_phone2" type="text" value="{building/tilsyn_phone2}" class="pure-input-3-4" />
				</div>
				<div class="pure-control-group">
					<label for="field_tilsyn_email2">
						<xsl:value-of select="php:function('lang', 'Tilsynsvakt email')" />
					</label>
					<input id="field_tilsyn_email2" name="tilsyn_email2" type="text" value="{building/tilsyn_email2}" class="pure-input-3-4" />
				</div>
				<xsl:if test="not(new_form)">
					<div class="pure-control-group">
						<label for="for_field_deactivate_application">
							<xsl:value-of select="php:function('lang', 'Deactivate application')"/>
						</label>
						<select id="for_field_deactivate_application" name="deactivate_application" class="pure-input-3-4" >
							<option value="1">
								<xsl:if test="building/deactivate_application=1">
									<xsl:attribute name="selected">checked</xsl:attribute>
								</xsl:if>
								<xsl:value-of select="php:function('lang', 'Yes')"/>
							</option>
							<option value="0">
								<xsl:if test="building/deactivate_application=0">
									<xsl:attribute name="selected">checked</xsl:attribute>
								</xsl:if>
								<xsl:value-of select="php:function('lang', 'No')"/>
							</option>
						</select>
					</div>
				</xsl:if>
				<xsl:if test="not(new_form)">
					<div class="pure-control-group">
						<label for="for_deactivate_calendar">
							<xsl:value-of select="php:function('lang', 'Deactivate calendar')"/>
						</label>
						<select id="for_deactivate_calendar" name="deactivate_calendar" class="pure-input-3-4" >
							<option value="1">
								<xsl:if test="building/deactivate_calendar=1">
									<xsl:attribute name="selected">checked</xsl:attribute>
								</xsl:if>
								<xsl:value-of select="php:function('lang', 'Yes')"/>
							</option>
							<option value="0">
								<xsl:if test="building/deactivate_calendar=0">
									<xsl:attribute name="selected">checked</xsl:attribute>
								</xsl:if>
								<xsl:value-of select="php:function('lang', 'No')"/>
							</option>
						</select>
					</div>
				</xsl:if>
				<xsl:if test="not(new_form)">
					<div class="pure-control-group">
						<label for="for_deactivate_sendmessage">
							<xsl:value-of select="php:function('lang', 'Deactivate send message')"/>
						</label>
						<select id="for_deactivate_sendmessage" name="deactivate_sendmessage" class="pure-input-3-4" >
							<option value="1">
								<xsl:if test="building/deactivate_sendmessage=1">
									<xsl:attribute name="selected">checked</xsl:attribute>
								</xsl:if>
								<xsl:value-of select="php:function('lang', 'Yes')"/>
							</option>
							<option value="0">
								<xsl:if test="building/deactivate_sendmessage=0">
									<xsl:attribute name="selected">checked</xsl:attribute>
								</xsl:if>
								<xsl:value-of select="php:function('lang', 'No')"/>
							</option>
						</select>
					</div>
				</xsl:if>
				<xsl:if test="not(new_form) and building/extra=1">
					<div class="pure-control-group">
						<label for="for_extra_kalendar">
							<xsl:value-of select="php:function('lang', 'Extra kalendar for public opening times')"/>
						</label>
						<select id="for_extra_kalendar" name="extra_kalendar" class="pure-input-3-4" >
							<option value="1">
								<xsl:if test="building/extra_kalendar=1">
									<xsl:attribute name="selected">checked</xsl:attribute>
								</xsl:if>
								<xsl:value-of select="php:function('lang', 'Yes')"/>
							</option>
							<option value="0">
								<xsl:if test="building/extra_kalendar=0">
									<xsl:attribute name="selected">checked</xsl:attribute>
								</xsl:if>
								<xsl:value-of select="php:function('lang', 'No')"/>
							</option>
						</select>
					</div>
				</xsl:if>
				<div class="pure-control-group">
					<label for="field_banedagbok_venue_unit_id">
						<xsl:value-of select="php:function('lang', 'banedagbok_venue_unit_id')"/>
					</label>
					<input type="text" inputmode="numeric" pattern="[1-9][0-9]*" maxlength="10" id="field_banedagbok_venue_unit_id" name="banedagbok_venue_unit_id" value="{building/banedagbok_venue_unit_id}" class="pure-input-3-4" aria-describedby="field_banedagbok_venue_unit_id_help"/>
					<div id="field_banedagbok_venue_unit_id_help" class="pure-form-message-inline">
						<xsl:value-of select="php:function('lang', 'banedagbok_building_venue_help')"/>
					</div>
				</div>
				<xsl:apply-templates select="banedagbok_courts"/>
				<div class="pure-control-group">
					<label for="field_calendar_text">
						<xsl:value-of select="php:function('lang', 'Calendar text')" />
					</label>
					<textarea id="field_calendar_text" name="calendar_text" type="text" class="pure-input-3-4" >
						<xsl:value-of select="building/calendar_text"/>
					</textarea>
				</div>
<!--				<div class="pure-control-group">
					<label for="field_description">
						<xsl:value-of select="php:function('lang', 'Description')" />
					</label>
					<div class="custom-container pure-input-3-4">
						<textarea id="field_description" name="description" type="text" class="pure-input-1" >
							<xsl:value-of select="building/description"/>
						</textarea>
					</div>
				</div>-->

				<xsl:for-each select="langs">
					<xsl:variable name="lang">
						<xsl:value-of select="lang"/>
					</xsl:variable>
					<div class="pure-control-group">
						<label for="field_description_json_{$lang}">
							<xsl:value-of select="php:function('lang', 'Description')" />
							<xsl:text> </xsl:text>
							<xsl:value-of select="name"/>
						</label>
						<div class="custom-container pure-input-3-4">
							<textarea id="field_description_json_no" name="description_json[{$lang}]" type="text" class="pure-input-1" >
								<xsl:value-of disable-output-escaping="yes" select="description"/>
							</textarea>
						</div>
					</div>
				</xsl:for-each>

				<xsl:for-each select="langs">
					<xsl:variable name="lang">
						<xsl:value-of select="lang"/>
					</xsl:variable>
					<div class="pure-control-group">
						<label for="field_short_description_{$lang}">
							<xsl:value-of select="php:function('lang', 'short_description')" />
							<xsl:text> </xsl:text>
							<xsl:value-of select="name"/>
						</label>
						<input id="field_short_description_{$lang}" name="short_description[{$lang}]" type="text" maxlength="255" class="pure-input-3-4">
							<xsl:attribute name="value">
								<xsl:value-of select="short_description"/>
							</xsl:attribute>
						</input>
					</div>
				</xsl:for-each>

				<div class="pure-control-group">
					<label for="field_opening_hours">
						<xsl:value-of select="php:function('lang', 'Opening hours')" />
					</label>
					<div class="custom-container pure-input-3-4">
						<textarea id="field_opening_hours" name="opening_hours" type="text" class="pure-input-1" >
							<xsl:value-of select="building/opening_hours"/>
						</textarea>
					</div>
				</div>
			</div>
		</div>
		<div class="form-buttons">
			<input type="submit" class="button pure-button pure-button-primary">
				<xsl:attribute name="value">
					<xsl:choose>
						<xsl:when test="new_form">
							<xsl:value-of select="php:function('lang', 'Create')"/>
						</xsl:when>
						<xsl:otherwise>
							<xsl:value-of select="php:function('lang', 'Save')"/>
						</xsl:otherwise>
					</xsl:choose>
				</xsl:attribute>
			</input>
			<input type="button" class="pure-button pure-button-primary" name="cancel">
				<xsl:attribute name="onclick">window.location="<xsl:value-of select="building/cancel_link"/>"</xsl:attribute>
				<xsl:attribute name="value">
					<xsl:value-of select="php:function('lang', 'Cancel')" />
				</xsl:attribute>
			</input>
		</div>
	</form>
</xsl:template>

<!-- The court table (part of GH issue 1583). building_banedagbok.js adds the courts that have no link yet. -->
<xsl:template match="banedagbok_courts" xmlns:php="http://php.net/xsl">
	<div id="banedagbok_courts" class="pure-control-group banedagbok-courts" role="group" aria-labelledby="banedagbok_courts_label"
		data-building-id="{building_id}" data-venue-unit-id="{venue_unit_id}"
		data-text-loading="{php:function('lang', 'banedagbok_building_courts_loading')}"
		data-text-save-first="{php:function('lang', 'banedagbok_building_courts_save_first')}"
		data-text-none="{php:function('lang', 'banedagbok_building_courts_none')}"
		data-text-unavailable="{php:function('lang', 'banedagbok_building_courts_unavailable')}"
		data-text-unlinked="{php:function('lang', 'banedagbok_building_court_unlinked')}">
		<xsl:if test="venue_unit_id = '' and not(stale)">
			<xsl:attribute name="hidden">hidden</xsl:attribute>
		</xsl:if>
		<label id="banedagbok_courts_label">
			<xsl:value-of select="php:function('lang', 'banedagbok_building_section')"/>
		</label>
		<div class="custom-container pure-input-3-4">
			<xsl:if test="error != ''">
				<p class="banedagbok-courts__error" role="alert">
					<xsl:value-of select="error"/>
				</p>
			</xsl:if>
			<p id="banedagbok_courts_status" class="banedagbok-courts__status" role="status" hidden="hidden"></p>
			<xsl:if test="may_write = 1 and (venue_unit_id != '' or stale)">
				<input type="hidden" name="banedagbok_court_links_posted" value="1"/>
				<input type="hidden" name="banedagbok_court_links_venue" value="{venue_unit_id}"/>
			</xsl:if>
			<xsl:if test="venue_unit_id != ''">
				<table id="banedagbok_courts_table" class="pure-table pure-table-bordered banedagbok-courts__table">
					<xsl:if test="not(courts)">
						<xsl:attribute name="hidden">hidden</xsl:attribute>
					</xsl:if>
					<thead>
						<tr>
							<th scope="col">
								<xsl:value-of select="php:function('lang', 'banedagbok_building_courts')"/>
							</th>
							<th scope="col">
								<xsl:value-of select="php:function('lang', 'banedagbok_building_court_resources')"/>
							</th>
						</tr>
					</thead>
					<tbody>
						<xsl:for-each select="courts">
							<xsl:call-template name="banedagbok_court_row">
								<xsl:with-param name="field" select="concat('banedagbok_court_links[', position(), ']')"/>
								<xsl:with-param name="may_write" select="../may_write"/>
							</xsl:call-template>
						</xsl:for-each>
					</tbody>
				</table>
				<template id="banedagbok_court_row">
					<xsl:call-template name="banedagbok_court_row">
						<xsl:with-param name="may_write" select="may_write"/>
					</xsl:call-template>
				</template>
				<div class="banedagbok-courts__help">
					<xsl:if test="may_write = 1">
						<xsl:value-of select="php:function('lang', 'banedagbok_building_court_resources_help')"/>
						<xsl:text> </xsl:text>
					</xsl:if>
					<xsl:value-of select="php:function('lang', 'banedagbok_building_courts_lane_help')"/>
				</div>
			</xsl:if>
			<xsl:if test="stale">
				<div id="banedagbok_courts_stale" class="banedagbok-courts__stale">
					<xsl:for-each select="stale">
						<xsl:variable name="label_id" select="concat('banedagbok_courts_stale_', venue_unit_id)"/>
						<p id="{$label_id}">
							<xsl:value-of select="php:function('lang', 'banedagbok_building_court_links_stale', string(venue_unit_id))"/>
						</p>
						<div role="group" aria-labelledby="{$label_id}">
							<ul>
								<xsl:for-each select="links">
									<li>
										<xsl:choose>
											<xsl:when test="../../may_write = 1">
												<label class="banedagbok-courts__delete">
													<input type="checkbox" name="banedagbok_court_links_delete[]" value="{key}">
														<xsl:if test="marked = 1">
															<xsl:attribute name="checked">checked</xsl:attribute>
														</xsl:if>
													</input>
													<span>
														<xsl:value-of select="php:function('lang', 'Delete')"/>
														<xsl:text> </xsl:text>
														<xsl:call-template name="banedagbok_stale_link"/>
													</span>
												</label>
											</xsl:when>
											<xsl:otherwise>
												<xsl:call-template name="banedagbok_stale_link"/>
											</xsl:otherwise>
										</xsl:choose>
									</li>
								</xsl:for-each>
							</ul>
						</div>
					</xsl:for-each>
					<xsl:if test="may_write = 1">
						<p>
							<xsl:value-of select="php:function('lang', 'banedagbok_building_court_links_delete_help')"/>
						</p>
					</xsl:if>
				</div>
			</xsl:if>
		</div>
	</div>
</xsl:template>

<!-- One court: of a court node, or empty with every option when called on banedagbok_courts itself. -->
<xsl:template name="banedagbok_court_row" xmlns:php="http://php.net/xsl">
	<xsl:param name="field"/>
	<xsl:param name="may_write"/>
	<tr>
		<td>
			<span class="banedagbok-courts__name"><xsl:value-of select="court"/></span>
			<span class="banedagbok-courts__no-upcoming" hidden="hidden">
				<xsl:text> (</xsl:text>
				<xsl:value-of select="php:function('lang', 'banedagbok_building_court_no_upcoming')"/>
				<xsl:text>)</xsl:text>
			</span>
		</td>
		<td>
			<xsl:choose>
				<xsl:when test="$may_write = 1">
					<input type="hidden" value="{court}">
						<xsl:if test="$field != ''">
							<xsl:attribute name="name"><xsl:value-of select="concat($field, '[court]')"/></xsl:attribute>
						</xsl:if>
					</input>
					<select multiple="multiple" aria-label="{court}">
						<xsl:if test="$field != ''">
							<xsl:attribute name="name"><xsl:value-of select="concat($field, '[resource_ids][]')"/></xsl:attribute>
						</xsl:if>
						<xsl:for-each select="options">
							<option value="{id}">
								<xsl:if test="selected = 1">
									<xsl:attribute name="selected">selected</xsl:attribute>
								</xsl:if>
								<xsl:call-template name="banedagbok_resource_name"/>
							</option>
						</xsl:for-each>
					</select>
				</xsl:when>
				<xsl:when test="options[selected = 1]">
					<xsl:for-each select="options[selected = 1]">
						<xsl:if test="position() != 1">, </xsl:if>
						<xsl:call-template name="banedagbok_resource_name"/>
					</xsl:for-each>
				</xsl:when>
				<xsl:otherwise>
					<xsl:value-of select="php:function('lang', 'banedagbok_building_court_unlinked')"/>
				</xsl:otherwise>
			</xsl:choose>
			<xsl:for-each select="inert">
				<p class="banedagbok-courts__inert">
					<xsl:value-of select="php:function('lang', 'banedagbok_building_court_link_inert', string(name))"/>
				</p>
			</xsl:for-each>
		</td>
	</tr>
</xsl:template>

<xsl:template name="banedagbok_stale_link">
	<xsl:value-of select="court"/>
	<xsl:text>: </xsl:text>
	<xsl:value-of select="resource"/>
</xsl:template>

<xsl:template name="banedagbok_resource_name" xmlns:php="http://php.net/xsl">
	<xsl:value-of select="name"/>
	<xsl:if test="active = 0">
		<xsl:text> (</xsl:text>
		<xsl:value-of select="php:function('lang', 'inactive')"/>
		<xsl:text>)</xsl:text>
	</xsl:if>
</xsl:template>
