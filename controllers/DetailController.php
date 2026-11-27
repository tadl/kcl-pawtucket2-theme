<?php
// Theme override based on Pawtucket 2.0.10; catalogue views and downloads never write usage data.
/* ----------------------------------------------------------------------
 * app/controllers/DetailController.php :
 * ----------------------------------------------------------------------
 * CollectiveAccess
 * Open-source collections management software
 * ----------------------------------------------------------------------
 *
 * Software by Whirl-i-Gig (http://www.whirl-i-gig.com)
 * Copyright 2013-2026 Whirl-i-Gig
 *
 * For more information visit http://www.CollectiveAccess.org
 *
 * This program is free software; you may redistribute it and/or modify it under
 * the terms of the provided license as published by Whirl-i-Gig
 *
 * CollectiveAccess is distributed in the hope that it will be useful, but
 * WITHOUT ANY WARRANTIES whatsoever, including any implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
 *
 * This source code is free and modifiable under the terms of
 * GNU General Public License. (http://www.gnu.org/copyleft/gpl.html). See
 * the "license.txt" file for details, or visit the CollectiveAccess web site at
 * http://www.CollectiveAccess.org
 *
 * ----------------------------------------------------------------------
 */
require_once(__CA_LIB_DIR__."/BaseSearchController.php");
require_once(__CA_LIB_DIR__."/MediaContentLocationIndexer.php");
require_once(__CA_LIB_DIR__.'/Media/MediaViewerManager.php');

require_once(__CA_LIB_DIR__.'/ApplicationPluginManager.php');
require_once(__CA_APP_DIR__."/controllers/FindController.php");
require_once(__CA_APP_DIR__."/helpers/printHelpers.php");
require_once(__CA_APP_DIR__."/helpers/exportHelpers.php");
require_once(__CA_LIB_DIR__.'/Parsers/ZipStream.php');
require_once(__DIR__.'/../helpers/catalogue_scope.php');

class DetailController extends FindController {
	# -------------------------------------------------------
	/**
	 *
	 */
	protected $opa_detail_types = null;

	/**
	 *
	 */
	protected $config = null;

	/**
	 *
	 */
	protected $ops_view_prefix = 'Details';

	/**
	 * Path to temporary download scratch file
	 */
	protected $ops_tmp_download_file_path = null;

	# -------------------------------------------------------
	public function __construct(&$po_request, &$po_response, $pa_view_paths=null) {
		parent::__construct($po_request, $po_response, $pa_view_paths);

		if ($this->request->config->get('pawtucket_requires_login')&&!($this->request->isLoggedIn())) {
			$this->response->setRedirect(caNavUrl($this->request, "", "LoginReg", "LoginForm"));
		}
		if (($this->request->config->get('deploy_bristol'))&&($this->request->isLoggedIn())) {
			if (!($id = urldecode($this->request->getActionExtra()))) { $id = $this->request->getParameter('id', pInteger); }

			$t_set_list = new ca_sets();
			$t_set = new ca_sets();
			$va_sets = $t_set_list->getSetsForUser(array("table" => "ca_objects", "user_id" => $this->request->getUserID(), "checkAccess" => $this->opa_access_values));
			$va_user_has_access = false;
			if (sizeof($va_sets) > 0) {
				foreach ($va_sets as $va_key => $va_set) {
					if($t_set->isInSet('ca_objects', $id, $va_set['set_id'])) {
						$va_user_has_access = true;
					}
				}
			}
			if ($va_user_has_access == false) {
				print "You do not have access to view this page.";
				die;
			}
		}

		$this->config = caGetDetailConfig();
		$this->opa_detail_types = $this->config->getAssoc('detailTypes');

		// expand to aliases
		foreach($this->opa_detail_types as $vs_code => $va_info) {
			if(is_array($va_aliases = caGetOption('aliases', $va_info, null))) {
				foreach($va_aliases as $vs_alias) {
					$this->opa_detail_types[$vs_alias] =& $this->opa_detail_types[$vs_code];
				}
			}
		}

		caSetPageCSSClasses(array("detail"));
		if (tadlCatalogueRootCode($this->request) !== '' && ($rep = (int)$this->request->getParameter('representation_id', pInteger)) > 0) {
			tadlRequireCatalogueRecord($this->request, 'ca_object_representations', $rep);
		}
		if (tadlCatalogueRootCode($this->request) !== '') {
			tadlRequireCatalogueMediaIdentifier($this->request, (string)$this->request->getParameter('identifier', pString));
		}
	}
	# -------------------------------------------------------
	/**
	 *
	 */
	public function __call($function, $args) {
		AssetLoadManager::register("panel");
		AssetLoadManager::register("mediaViewer");
		AssetLoadManager::register("carousel");
		AssetLoadManager::register("readmore");
		AssetLoadManager::register("maps");

		$o_search_config = caGetSearchConfig();

		$options = (isset($this->opa_detail_types[$function]['options']) && is_array($this->opa_detail_types[$function]['options'])) ? $this->opa_detail_types[$function]['options'] : array();
		//
		// Media viewer
		//
		if ($this->request->getActionExtra() == 'GetMediaInline') {
			return $this->GetMediaInline();
		}
		if ($this->request->getActionExtra() == 'GetMediaOverlay') {
			return $this->GetMediaOverlay();
		}
		if ($this->request->getActionExtra() == 'GetMediaData') {
			return $this->GetMediaData();
		}
		if ($this->request->getActionExtra() == 'DownloadAttributeMedia') {
			return $this->DownloadAttributeMedia();
		}
		if ($this->request->getActionExtra() == 'DownloadAttributeFile') {
			return $this->DownloadAttributeFile();
		}

		// Legacy summaries can expose arbitrary display fields or older cached PDFs.
		if ($this->request->getParameter('view', pString) === 'pdf') {
			$this->response->setHTTPResponseCode(410, 'Gone');
			$this->response->addHeader('Cache-Control', 'private, no-store');
			$this->response->addHeader('X-Robots-Tag', 'noindex, nofollow');
			$this->response->addContent(_t('Catalogue record exports are disabled.'));
			return;
		}

		$function = strtolower($function);
		$id = urldecode($this->request->getActionExtra());

		if (!isset($this->opa_detail_types[$function]) || !isset($this->opa_detail_types[$function]['table']) || (!($table = $this->opa_detail_types[$function]['table']))) {
			// invalid detail type – throw error
			throw new ApplicationException("Invalid detail type");
		}

		if (!($t_subject = Datamodel::getInstance($table, true))) {
			throw new ApplicationException("Invalid detail table");
		}
		$this->ops_tablename = $table;

		$use_alt_identifier_in_urls = caUseAltIdentifierInUrls($table);
		if ((($use_identifiers_in_urls = caUseIdentifiersInUrls()) || ($use_alt_identifier_in_urls)) && (substr($id, 0, 3) == "id:")) {
			$tmp = explode(":", $id);
			$id = (int)$tmp[1];
			$use_identifiers_in_urls = $use_alt_identifier_in_urls = false;
		}

		if($use_alt_identifier_in_urls && $t_subject->hasElement($use_alt_identifier_in_urls)) {
			$load_params = [$use_alt_identifier_in_urls => $id];
		} elseif ($use_identifiers_in_urls && $t_subject->getProperty('ID_NUMBERING_ID_FIELD')) {
			$load_params = [$t_subject->getProperty('ID_NUMBERING_ID_FIELD') => $id];
		} else {
			$load_params = [$t_subject->primaryKey() => (int)$id];
		}

		if (!($t_subject = call_user_func_array($t_subject->tableName().'::find', array($load_params, ['returnAs' => 'firstModelInstance'])))) {
			// invalid id - throw error
			throw new ApplicationException("Invalid id");
		}
		tadlRequireCatalogueRecord($this->request, $table, $t_subject->getPrimaryKey());
		$t_subject->autoConvertLineBreaks(true);

		//
		// Return facet content
		//
		if(($ps_facet = $this->request->getParameter('facet', pString)) || ($ps_remove_facet = $this->request->getParameter('removeCriterion', pString))) {
			$browse_type = $this->request->getParameter('browseType', pString);
			if (
				($browse_table = ((isset($this->opa_detail_types[$browse_type]) && isset($this->opa_detail_types[$browse_type]['table']))) ? $this->opa_detail_types[$browse_type]['table'] : null)
				&&
				($o_browse = caGetBrowseInstance($browse_table))
			) {
				if (!($this->request->getParameter('getFacet', pInteger))) {
					if ($ps_cache_key = $this->request->getParameter('key', pString)) {
						$o_browse->reload($ps_cache_key);
					}

					if ($ps_facet) {
						$o_browse->addCriteria($ps_facet, array($this->request->getParameter('id', pString)));
					} else {
						$o_browse->removeCriteria($ps_remove_facet, array($this->request->getParameter('removeID', pString)));
					}
					$o_browse->execute();
					$ps_cache_key = $o_browse->getBrowseID();
					$this->request->setParameter('key', $ps_cache_key);
				} else {
					$class = 'ca_objects';
					$o_browse = caGetBrowseInstance($class);
					if ($ps_cache_key = $this->request->getParameter('key', pString)) {
						$o_browse->reload($ps_cache_key);
					} else {
						$o_browse->addCriteria("collection_facet", $t_subject->getPrimaryKey() );
						$o_browse->execute();
					}
					return $this->getFacet($o_browse);
				}
			}
		}

		// Catalogue reads must not update counters or recently viewed records, even for staff.

		$this->view->setVar("config_options", $options);

		if (!caGetOption('disableExport', $options, false)) {
			// Exportables/printables
			// 	merge displays with drop-in print templates
			//
			$available_export_options = caGetAvailablePrintTemplates('summary', array('table' => $t_subject->tableName()));
			$this->view->setVar('export_formats', $available_export_options);

			$export_options = array();
			foreach($available_export_options as $vn_i => $format_info) {
				$export_options[$format_info['name']] = $format_info['code'];
			}
			// Get current display list
			$t_display = new ca_bundle_displays();
			foreach(caExtractValuesByUserLocale($t_display->getBundleDisplays(array('restrictToTypes' => [$t_subject->getTypeCode()], 'table' => $this->ops_tablename, 'user_id' => $this->request->getUserID(), 'access' => __CA_BUNDLE_DISPLAY_READ_ACCESS__, 'checkAccess' => caGetUserAccessValues($this->request)))) as $display) {
				$export_options[$display['name']] = "_display_".$display['display_id'];
			}
			ksort($export_options);
			$this->view->setVar('export_format_select', caHTMLSelect('export_format', $export_options, array('class' => 'searchToolsSelect'), array('value' => $this->view->getVar('current_export_format'), 'width' => '150px')));
		}

		#
		# Enforce access control
		#
		if(!caACLIsEnabled($t_subject, ['forPawtucket' => true]) && sizeof($this->opa_access_values) && ($t_subject->hasField('access')) && (!in_array($t_subject->get("access"), $this->opa_access_values))){
			$this->notification->addNotification(_t("This item is not available for view"), __NOTIFICATION_TYPE_INFO__);
			$this->response->setRedirect(caNavUrl($this->request, "", "", "", ""));
			return;
		}

		if ($this->request->config->get("{$table}_dont_use_labels")) {
			MetaTagManager::setWindowTitle($this->request->config->get("app_display_name").$this->request->config->get("page_title_delimiter").$t_subject->getTypeName().$this->request->config->get("page_title_delimiter").(($idno = $t_subject->get($t_subject->getProperty('ID_NUMBERING_ID_FIELD'))) ? "{$idno}" : ""));
		} else {
			MetaTagManager::setWindowTitle($this->request->config->get("app_display_name").$this->request->config->get("page_title_delimiter").$t_subject->getTypeName().$this->request->config->get("page_title_delimiter").$t_subject->get('preferred_labels').(($idno = $t_subject->get($t_subject->getProperty('ID_NUMBERING_ID_FIELD'))) ? " [{$idno}]" : ""));
		}
		$type = $t_subject->getTypeCode();

		$t_subject->doHighlighting($o_search_config->get("do_highlighting"));

		$this->view->setVar('detailType', $table);
		$this->view->setVar('item', $t_subject);
		$this->view->setVar('itemType', $type);

		caAddPageCSSClasses(array($table, $function, $type));

		$o_context = ResultContext::getResultContextForLastFind($this->request, $table);

		$result_desc = $o_context->getResultDesc();
		$this->view->setVar('resultDesc', $result_desc[$t_subject->getPrimaryKey()] ?? null);

		if($o_context->findType() === 'multisearch') {
			if(!in_array($t_subject->getPrimaryKey(), $o_context->getResultList())) {
				// try to find context that contains item
				$search_config = caGetSearchConfig();
				$blocks = array_filter($search_config->getAssoc('multisearchTypes') ?? [], function($v) use ($table) {
					return ($v['table'] === $table);
				});
				foreach($blocks as $block => $block_info) {
					if($block === $o_context->findSubType()) { continue; }
					if($o_new_context = new ResultContext($this->request, $table, 'multisearch', $block)) {
						if(in_array($t_subject->getPrimaryKey(), $o_new_context->getResultList())) {
							$o_context = $o_new_context;
							break;
						}
					}
				}
			}
		}

		if (tadlCatalogueRootCode($this->request) !== '') {
			$old_ids = (array)$o_context->getResultList();
			$scoped_ids = tadlCatalogueIDs($this->request, $table, $old_ids);
			if ($scoped_ids !== $old_ids) { $o_context->setResultList($scoped_ids); }
		}
		$this->view->setVar('previousID', $vn_previous_id = $o_context->getPreviousID($t_subject->getPrimaryKey()));
		$this->view->setVar('nextID', $vn_next_id = $o_context->getNextID($t_subject->getPrimaryKey()));
		$this->view->setVar('previousURL', caDetailUrl($this->request, $table, $vn_previous_id));
		$this->view->setVar('nextURL', caDetailUrl($this->request, $table, $vn_next_id));

		$this->view->setVar('previousLink', ($vn_previous_id > 0) ? caDetailLink($this->request, caGetOption('previousLink', $options, _t('Previous')), '', $table, $vn_previous_id, [], ['aria-label' => _t('Previous')]) : '');
		$this->view->setVar('nextLink', ($vn_next_id > 0) ? caDetailLink($this->request, caGetOption('nextLink', $options, _t('Next')), '', $table, $vn_next_id, [], ['aria-label' => _t('Next')]) : '');

		$params = [];
		$params["row_id"] = $t_subject->getPrimaryKey(); # --- used to jump to the last viewed item in the search/browse results
		$this->view->setVar('resultsLink', ResultContext::getResultsLinkForLastFind($this->request, $table, caGetOption('resultsLink', $options, _t('Back')), null, $params, ['aria-label' => _t('Back')]));
		$this->view->setVar('resultsURL', ResultContext::getResultsUrlForLastFind($this->request, $table, $params));


		//
		// Representation viewer
		//
		if (method_exists($t_subject, 'getPrimaryRepresentationInstance')) {
			if($pn_representation_id = $this->request->getParameter('representation_id', pInteger)){
				$t_representation = Datamodel::getInstance("ca_object_representations", true);
				$t_representation->load($pn_representation_id);
			}else{
				$t_representation = $t_subject->getPrimaryRepresentationInstance(array("checkAccess" => $this->opa_access_values));
			}
			if ($t_representation) {
				$this->view->setVar("t_representation", $t_representation);
				$this->view->setVar("representation_id", $t_representation->get("representation_id"));
			}else{
				$t_representation = Datamodel::getInstance("ca_object_representations", true);
				$this->view->setVar("representation_id", null);
			}
			if(!is_array($media_display_info = caGetMediaDisplayInfo('detail', $t_representation->getMediaInfo('media', 'original', 'MIMETYPE')))) { $media_display_info = []; }

			$default_annotation_id = $start_timecode = null;

			if($start_timecode = $this->request->getParameter('start', pString)) {
				// Timecode specified
			} elseif(
				($annotation_identifier = $this->request->getParameter(['annotation', 'clip'], pString)) &&
				(($options['annotationIdentifier'] ?? null) &&
				($t_instance = ca_representation_annotations::findAsInstance([$options['annotationIdentifier'] => $annotation_identifier])))
			) {
				$default_annotation_id = $t_instance->get('ca_representation_annotations.annotation_id');
			} elseif($item_match_desc = $result_desc[$t_subject->getPrimaryKey()] ?? null) {
				// Search matched annotation?
				foreach($item_match_desc['desc'] as $m) {
					if($m['table'] === 'ca_representation_annotations') {
						$default_annotation_id = $m['field_row_id'];
						break;
					}
					if($m['table'] === 'ca_representation_annotation_labels') {
						if($t_instance = ca_representation_annotation_labels::findAsInstance($m['field_row_id'])) {
							$default_annotation_id = $t_instance->get('ca_representation_annotation_labels.annotation_id');
							break;
						}
					}
				}
			}
			$this->view->setVar('representationViewerPrimaryOnly', $rep_viewer_primary_only = caGetOption('representationViewerPrimaryOnly', $options, false));
			$this->view->setVar('representationViewer',
				caRepresentationViewer(
					$this->request,
					$t_subject,
					$t_subject,
					array_merge($options, $media_display_info,
						[
							'display' => 'detail',
							'showAnnotations' => (bool)($options['enableAnnotations'] ?? false),
							'defaultAnnotationID' => $default_annotation_id,	// jump to specific annotation?
							'startTimecode' => $start_timecode,				// jump to specific time?
							'primaryOnly' => caGetOption('representationViewerPrimaryOnly', $options, false),
							'dontShowPlaceholder' => caGetOption('representationViewerDontShowPlaceholder', $options, false),
							'captionTemplate' => caGetOption('representationViewerCaptionTemplate', $options, false),
							'checkAccess' => $this->opa_access_values
						]
					)
				)
			);
			$this->view->setVar('representationViewerThumbnailBar',
				caObjectRepresentationThumbnails($this->request, $this->view->getVar("representation_id"), $t_subject, array_merge($options, ["returnAs" => "bsCols", "linkTo" => "carousel", "bsColClasses" => "smallpadding col-sm-3 col-md-3 col-xs-4", "primaryOnly" => $rep_viewer_primary_only ? 1 : 0]))
			);
		}

		//
		// map
		//
		if (!is_array($map_attributes = caGetOption(['mapAttributes', 'map_attributes'], $options, array())) || !sizeof($map_attributes)) {
			if ($map_attribute = caGetOption(['mapAttribute', 'map_attribute'], $options, false)) { $map_attributes = array($map_attribute); }
		}

		$this->view->setVar("map", "");
		if(is_array($map_attributes) && sizeof($map_attributes)) {
			$o_map = new GeographicMap((($vn_width = caGetOption(['mapWidth', 'map_width'], $options, false)) ? $vn_width : 285), (($vn_height = caGetOption(['mapHeight', 'map_height'], $options, false)) ? $vn_height : 200), 'map');

			$qr_relative_to = null;
			if($map_relative_to = caGetOption('map_relative_to', $options, null)) {
				$qr_relative_to = $t_subject->getRelatedItems($map_relative_to, ['returnAs' => 'searchResult']);
			}
			$vn_mapped_count = 0;
			foreach($map_attributes as $map_attribute) {
				if ($t_subject->get($map_attribute)){
					$map_fuzz_level = null;
					if(is_array($map_fuzz_config = caGetOption('mapFuzz', $options, null))) {
						$when = $map_fuzz_config['when'] ?? null;
						if(($when && $t_subject->evaluateExpression($map_fuzz_config['when'])) || !$when) {
							$map_fuzz_level = $map_fuzz_config['level'] ?? null;
						}
					} else{
						$map_fuzz_level = $map_fuzz_config;
					}
					$ret = $o_map->mapFrom($qr_relative_to ? $qr_relative_to : $t_subject, $map_attribute, array('labelTemplate' => caGetOption('mapLabelTemplate', $options, false), 'contentTemplate' => caGetOption('mapContentTemplate', $options, false), 'fuzz' => (int)$map_fuzz_level));
					$vn_mapped_count += $ret['items'];
				}
			}

			if ($vn_mapped_count > 0) {
				$this->view->setVar("map", $o_map->render('HTML', array('zoomLevel' => caGetOption(['mapZoomLevel', 'zoom_level'], $options, null), 'minZoomLevel' => caGetOption(['mapMinZoomLevel'], $options, null), 'maxZoomLevel' => caGetOption(['mapMaxZoomLevel'], $options, null))));
			}
		}

		// Filtering of related items
		if (($t_subject->tableName() != 'ca_objects') && (!$this->opa_detail_types[$function]['disableRelatedItemsBrowse'])) {
			$class = 'ca_objects';
			$o_browse = caGetBrowseInstance($class);
			if ($ps_cache_key = $this->request->getParameter('key', pString)) {
				$o_browse->reload($ps_cache_key);
			} else {
				$o_browse->addCriteria("collection_facet", $t_subject->getPrimaryKey() );
				$ps_cache_key = $o_browse->getBrowseID();
			}
			$o_browse->execute();

			$this->view->setVar('key', $o_browse->getBrowseID());
			$this->view->setVar('browse', $o_browse);
			//
			// Facets
			//
			if ($facet_group = caGetOption('facetGroup', $browse_info, null)) {
				$o_browse->setFacetGroup($facet_group);
			}

			$o_browse->execute();
			$available_facet_list = caGetOption('availableFacets', $browse_info, null);
			$facets = $o_browse->getInfoForAvailableFacets();
			foreach($facets as $facet_name => $facet_info) {
				if(isset($base_criteria[$facet_name])) { continue; } // skip base criteria
				$facets[$facet_name]['content'] = $o_browse->getFacet($facet_name, array("checkAccess" => $this->opa_access_values, 'checkAvailabilityOnly' => caGetOption('deferred_load', $facet_info, false, array('castTo' => 'bool'))));
			}
			$this->view->setVar('facets', $facets);

			$this->view->setVar('key', $key = $o_browse->getBrowseID());

			Session::setVar($function.'_last_browse_id', $key);


			// remove base criteria from display list
			if (is_array($base_criteria)) {
				foreach($base_criteria as $base_facet => $criteria_value) {
					unset($criteria[$base_facet]);
				}
			}
			$criteria = $o_browse->getCriteriaWithLabels();

			$criteria_for_display = array();
			foreach($criteria as $facet_name => $criterion) {
				$facet_info = $o_browse->getInfoForFacet($facet_name);
				foreach($criterion as $vn_criterion_id => $criterion) {
					$criteria_for_display[] = array('facet' => $facet_info['label_singular'], 'facet_name' => $facet_name, 'value' => $criterion, 'id' => $vn_criterion_id);
				}
			}
			$this->view->setVar('criteria', $criteria_for_display);

			$o_rel_context = new ResultContext($this->request, 'ca_objects', 'detailrelated', $function);
			$o_rel_context->setParameter('key', $key);
			$o_rel_context->setAsLastFind(true);

			$qr_rel_res = $o_browse->getResults();
			$o_rel_context->setResultList($qr_rel_res->getPrimaryKeyValues(1000));

			$o_rel_context->saveContext();
		}

		//
		// comments, tags, rank
		//
		$this->view->setVar('commentsEnabled', (bool)$options['enableComments']);

		if ((bool)$options['enableComments']) {
			$this->view->setVar('averageRank', $t_subject->getAverageRating(true));
			$this->view->setVar('numRank', $t_subject->getNumRatings(true));

			#
			# User-generated comments, tags and ratings
			#
			$user_comments = $t_subject->getComments(null, true);
			$comments = array();
			if (is_array($user_comments)) {
				foreach($user_comments as $user_comment){
					if($user_comment["comment"] || $user_comment["media1"] || $user_comment["media2"] || $user_comment["media3"] || $user_comment["media4"]){
						# TODO: format date based on locale
						$user_comment["date"] = date("n/j/Y", $user_comment["created_on"]);

						# -- get name of commenter
						if($user_comment["user_id"]){
							$t_user = new ca_users($user_comment["user_id"]);
							$user_comment["author"] = $t_user->getName();
						}elseif($user_comment["name"]){
							$user_comment["author"] = $user_comment["name"];
						}
						$comments[] = $user_comment;
					}
				}
			}
			$this->view->setVar('comments', $comments);


			$user_tags = $t_subject->getTags(null, true);
			$tags = array();

			if (is_array($user_tags)) {
				foreach($user_tags as $user_tag){
					if(!in_array($user_tag["tag"], $tags)){
						$tags[] = $user_tag["tag"];
					}
				}
			}
			$this->view->setVar('tags_array', $tags);
			$this->view->setVar('tags', implode(", ", $tags));

			$this->view->setVar("itemComments", caDetailItemComments($this->request, $t_subject->getPrimaryKey(), $t_subject, $comments, $tags));
		} else {
			$this->view->setVar("itemComments", '');
		}

		//
		// Set row_id for use within the view
		//
		$this->view->setVar('id', $id);
		$this->view->setVar($t_subject->primaryKey(), $id);


		//
		// share link
		//
		$this->view->setVar('shareEnabled', (bool)$options['enableShare']);

		$options['shareLabel'] ? $ps_label = $options['shareLabel'] : $ps_label = 'Share';

		$this->view->setVar("shareLink", "<a href='#' onclick='caMediaPanel.showPanel(\"".caNavUrl($this->request, '', 'Detail', 'ShareForm', array("tablename" => $t_subject->tableName(), "item_id" => $t_subject->getPrimaryKey()))."\"); return false;'>".$ps_label."</a>");

		// find view
		//		first look for type-specific view
		$path = "Details/{$table}_default_html.php";		// If no type specific view use the default
		if ($subject_type_code = $t_subject->getTypeCode()) {
			if (is_array($type_codes = caMakeTypeList($table, [$subject_type_code]))) {
				$type_codes = array_merge($type_codes, caMakeTypeList($table, $t_subject->getTypeInstance()->getHierarchyAncestors($t_subject->getTypeID(), ['idsOnly' => true]), ['dontIncludeSubtypesInTypeRestriction' => true]));
				foreach($type_codes as $type_code) {   // try more specific types first
					if ($this->viewExists("Details/{$table}_{$type_code}_html.php")) {
						$path = "Details/{$table}_{$type_code}_html.php";
						break;
					}
				}
			}
		}

		$this->view->setVar('pageUrl', $this->request->getRequestUrl(true));

		$this->view->setVar('pdfEnabled', (bool)$options['enablePDF']);
		caDoTemplateTagSubstitution($this->view, $t_subject, $path, ['checkAccess' => $this->opa_access_values]);
		$this->render($path);
	}
	# -------------------------------------------------------
	/**
	 * Returns list of *timebased* (audio/video) annotations to display
	 *
	 * Expects the following request parameters:
	 *		object_id = the id of the ca_objects record to display
	 *		representation_id = the id of the ca_object_representations record to display; the representation must belong to the specified object
	 *
	 *	Optional request parameters:
	 *		version = The version of the representation to display. If omitted the display version configured in media_display.conf is used
	 *
	 */
	public function GetTimebasedRepresentationAnnotationList() {
		$representation_id 		= $this->request->getParameter('representation_id', pInteger);
		tadlRequireCatalogueRecord($this->request, 'ca_object_representations', $representation_id);
		$t_rep = new ca_object_representations($representation_id);
		if (!$this->canViewAnnotations($t_rep)) { return $this->detailNotFound(); }

		$detail_type			= $this->request->getParameter('context', pString) ?: 'objects';
		$default_annotation_id 	= $this->request->getParameter('default_annotation_id', pInteger);
		$start_timecode 		= $this->request->getParameter('start_timecode', pString);

		$start_time = null;
		if($start_timecode) {
			$tc = new TimecodeParser($start_timecode);
			$start_time = $tc->getSeconds();
		}
		$detail_options 		= (isset($this->opa_detail_types[$detail_type]['options']) && is_array($this->opa_detail_types[$detail_type]['options'])) ? $this->opa_detail_types[$detail_type]['options'] : array();

		$vs_template = $detail_options['displayAnnotationTemplate'] ?? '^ca_representation_annotations.preferred_labels.name';

		$props = $t_rep->getMediaInfo('media', 'original', 'PROPERTIES');
		$annotation_list = $annotation_times = array();
		$qr_annotations = null;
		if (
			is_array($annotations = $t_rep->getAnnotations(array('idsOnly' => true))) //$t_rep->get('ca_representation_annotations.annotation_id', array('returnAsArray' => true)))
			&&
			sizeof($annotations)
			&&
			($qr_annotations = caMakeSearchResult('ca_representation_annotations', $annotations))
		) {
			while($qr_annotations->nextHit()) {
				if (!preg_match('!^TimeBased!', $qr_annotations->getAnnotationType())) { continue; }
				$annotation_list[$qr_annotations->getPrimaryKey()] = $qr_annotations->getWithTemplate($vs_template);
				$annotation_times[] = array((float)$qr_annotations->getPropertyValue('startTimecode', true) - (float)$props['timecode_offset'], (float)$qr_annotations->getPropertyValue('endTimecode', true) - (float)$props['timecode_offset']);
			}
			$qr_annotations->seek(0);
		}

		$this->view->setVar('representation_id', $representation_id);
		$this->view->setVar('annotation_list', $annotation_list);
		$this->view->setVar('annotation_times', $annotation_times);
		$this->view->setVar('default_annotation_id', $default_annotation_id);
		$this->view->setVar('start_time', $start_time);
		$this->view->setVar('annotations_search_results', $qr_annotations);
		$this->view->setVar('player_name', "caMediaOverlayTimebased_{$representation_id}_detail");

		$this->render('Details/annotations_html.php');
	}
	# -------------------------------------------------------
	/**
	 *
	 */
	public function SearchWithinMedia() {
		$representation_id = $this->request->getParameter('representation_id', pInteger);
		tadlRequireCatalogueRecord($this->request, 'ca_object_representations', $representation_id);
		$q = $this->request->getParameter('q', pString);

		$results = MediaContentLocationIndexer::SearchWithinMedia($q, 'ca_object_representations', $representation_id, 'media');
		$this->view->setVar('results', $results);

		$this->render('Details/object_representation_within_media_search_results_json.php');
	}
	# -------------------------------------------------------
	/**
	 * Download all media attached to specified object (not necessarily open for editing)
	 * Includes all representation media attached to the specified object + any media attached to other
	 * objects in the same object hierarchy as the specified object. Used by the book viewer interfacce to
	 * initiate a download.
	 *
	 * TODO: make configurable
	 */
	public function DownloadMedia() {
		if (!caObjectsDisplayDownloadLink($this->request)) {
			$this->postError(1100, _t('Cannot download media'), 'DetailController->DownloadMedia');
			return;
		}

		$o_app_plugin_manager = new ApplicationPluginManager();

		$pn_object_id = $this->request->getParameter('object_id', pInteger);
		$pb_exclude_ancestors = $this->request->getParameter('exclude_ancestors', pInteger);
		if ($this->request->getParameter('value_id', pInteger)) {
			return $this->detailNotFound();
		}
		tadlRequireCatalogueRecord($this->request, 'ca_objects', $pn_object_id);
		$t_object = new ca_objects($pn_object_id);
		if (!$this->isReadableDetailRecord($t_object, 'ca_object_representations')) {
			return $this->detailNotFound();
		}

		$ps_version = $this->request->getParameter('version', pString);

		if (!$ps_version) { $ps_version = 'original'; }
		$this->view->setVar('version', $ps_version);

		if($pb_exclude_ancestors){
			$va_ancestor_ids = array($pn_object_id);
		}else{
			$va_ancestor_ids = $t_object->getHierarchyAncestors(null, array('idsOnly' => true, 'includeSelf' => true));
			if ($vn_parent_id = array_pop($va_ancestor_ids)) {
				$t_object->load($vn_parent_id);
				if(!sizeof($this->opa_access_values) || (in_array($t_object->get("access"), $this->opa_access_values))){
					array_unshift($va_ancestor_ids, $vn_parent_id);
				}
			}
		}
		$va_child_ids = $t_object->get("ca_objects.children.object_id", array("returnWithStructure" => true, "checkAccess" => $this->opa_access_values));

		foreach($va_ancestor_ids as $vn_id) {
			array_unshift($va_child_ids, $vn_id);
		}

		$vn_c = 1;
		$va_file_names = array();
		$va_file_paths = array();

		// Allow plugins to modify object_id list
		$va_child_ids =  $o_app_plugin_manager->hookDetailDownloadMediaObjectIDs($va_child_ids);
		$va_child_ids = array_unique($va_child_ids);
		$va_child_ids = tadlCatalogueIDs($this->request, 'ca_objects', $va_child_ids);

		foreach($va_child_ids as $vn_object_id) {
			$t_child_object = new ca_objects($vn_object_id);
			if (!$this->isReadableDetailRecord($t_child_object, 'ca_object_representations')) { continue; }

			$va_reps = $t_child_object->getRepresentations(array($ps_version), null, array("checkAccess" => $this->opa_access_values));
			$vs_idno = $t_child_object->get('idno');

			foreach($va_reps as $vn_representation_id => $va_rep) {
				$t_rep = new ca_object_representations($vn_representation_id);
				$va_rep_info = $va_rep['info'][$ps_version] ?? null;
				if (!$va_rep_info || !$this->canDownloadRepresentation($t_child_object, $t_rep, $ps_version)) { continue; }

				$vs_filename = caGetRepresentationDownloadFileName('ca_objects', ['idno' => $vs_idno, 'index' => $vn_c, 'version' => $ps_version, 'extension' => $va_rep_info['EXTENSION'], 'original_filename' => $va_rep['info']['original_filename'], 'representation_id' => $vn_representation_id]);

				$va_file_names[$vs_filename] = true;
				$this->view->setVar('version_download_name', $vs_filename);

				//
				// Perform metadata embedding
				if (!($vs_path = $this->ops_tmp_download_file_path = caEmbedMediaMetadataIntoFile($t_rep, $ps_version))) {
					$vs_path = $t_rep->getMediaPath('media', $ps_version);
				}
				$va_file_paths[$vs_path] = $vs_filename;

				$vn_c++;
			}
		}

		// Allow plugins to modify file path list
		$va_file_paths = $o_app_plugin_manager->hookDetailDownloadMediaFilePaths($va_file_paths);
		if (!$va_file_paths) { return $this->detailNotFound(); }

		if (sizeof($va_file_paths) > 1) {
			if (!($vn_limit = ini_get('max_execution_time'))) { $vn_limit = 30; }
			set_time_limit($vn_limit * 2);
			$o_zip = new ZipStream();
			foreach($va_file_paths as $vs_path => $vs_name) {
				$o_zip->addFile($vs_path, $vs_name);
			}
			$this->view->setVar('zip_stream', $o_zip);
			$this->view->setVar('archive_name', preg_replace('![^A-Za-z0-9\.\-]+!', '_', $t_object->get('idno')).'.zip');

			$vn_rc = $this->render('Details/download_file_binary.php');

			// The destructor cleans only embedded temporary copies; originals stay untouched.
		} else {
			foreach($va_file_paths as $vs_path => $vs_name) {
				$this->view->setVar('archive_path', $vs_path);
				$this->view->setVar('archive_name', $vs_name);
			}
			$vn_rc = $this->render('Details/download_file_binary.php');
		}

		return $vn_rc;
	}
	# -------------------------------------------------------
	/**
	 * Download single representation from currently open object
	 *
	 * TODO: remove and route all references to DownloadMedia()
	 */
	public function DownloadRepresentation() {
		if (!caObjectsDisplayDownloadLink($this->request)) {
			$this->postError(1100, _t('Cannot download media'), 'DetailController->DownloadMedia');
			return;
		}

		$ps_context = $this->request->getParameter('context', pString) ?: 'objects';

		if ($ps_context == 'gallery') {
			$va_context = [
				'table' => 'ca_objects'
			];
		} elseif (!is_array($va_context = $this->opa_detail_types[$ps_context] ?? null)) {
			throw new ApplicationException(_t('Invalid context'));
		}

		if (!($t_instance = Datamodel::getInstance($va_context['table'], true))) {
			throw new ApplicationException(_t('Invalid context'));
		}


		if (!($vn_object_id = $this->request->getParameter('object_id', pInteger))) {
			$vn_object_id = $this->request->getParameter('id', pInteger);
		}
		$t_instance->load($vn_object_id);
		if (!$this->isReadableDetailRecord($t_instance, 'ca_object_representations')) { return $this->detailNotFound(); }
		$pn_representation_id = (int)$this->request->getParameter('representation_id', pInteger);
		$attached = (array)$t_instance->getRepresentationIDs(['checkAccess' => $this->opa_access_values]);
		if (!isset($attached[$pn_representation_id])) { return $this->detailNotFound(); }

		$t_rep = new ca_object_representations($pn_representation_id);
		$ps_version = $this->request->getParameter('version', pString) ?: 'original';
		if (!$this->canDownloadRepresentation($t_instance, $t_rep, $ps_version)
			|| !in_array($ps_version, (array)$t_rep->getMediaVersions('media'), true)) {
			return $this->detailNotFound();
		}
		$this->view->setVar('representation_id', $pn_representation_id);
		$this->view->setVar('t_object_representation', $t_rep);
		$this->view->setVar('version', $ps_version);

		$va_rep_info = $t_rep->getMediaInfo('media', $ps_version);
		if (!is_array($va_rep_info) || empty($va_rep_info['EXTENSION'])) { return $this->detailNotFound(); }
		$this->view->setVar('version_info', $va_rep_info);

		$va_info = $t_rep->getMediaInfo('media');

		$vs_filename = caGetRepresentationDownloadFileName($va_context['table'], ['idno' => $t_instance->get('idno'), 'index' => null, 'version' => $ps_version, 'extension' => $va_rep_info['EXTENSION'], 'original_filename' => $va_info['ORIGINAL_FILENAME'], 'representation_id' => $pn_representation_id]);
		$this->view->setVar('version_download_name', $vs_filename);


		//
		// Perform metadata embedding
		if ($this->ops_tmp_download_file_path = caEmbedMediaMetadataIntoFile($t_rep, $ps_version)) {
			$this->view->setVar('version_path', $this->ops_tmp_download_file_path);
		} else {
			$this->view->setVar('version_path', $t_rep->getMediaPath('media', $ps_version));
		}
		$this->render('Details/object_representation_download_binary.php', true);
	}
	# -------------------------------------------------------
	# Tagging and commenting
	# -------------------------------------------------------
	/**
	 *
	 */
	public function CommentForm() {
		// Catalogue comments and tags are edited in Providence.
		$this->response->addHeader('Cache-Control', 'private, no-store');
		$this->response->setHTTPResponseCode(404, 'Not Found');
	}
	# -------------------------------------------------------
	/**
	 *
	 */
	public function SaveCommentTagging() {
		// Catalogue annotations, comments and tags are edited in Providence.
		$this->response->addHeader('Cache-Control', 'private, no-store');
		$this->response->setHTTPResponseCode(404, 'Not Found');
	}
	# -------------------------------------------------------
	# Sharing is disabled for KCL's newspaper detail.
	# -------------------------------------------------------
	public function ShareForm() {
		return $this->detailNotFound();
	}

	public function SendShare() {
		return $this->detailNotFound();
	}
	# -------------------------------------------------------
	# File and media attribute bundle downloads
	# -------------------------------------------------------
	public function DownloadAttributeFile($options=null) {
		return $this->downloadAttribute(15);
	}

	public function DownloadAttributeMedia($options=null) {
		return $this->downloadAttribute(16);
	}

	public function DownloadVTT($options=null) {
		return $this->detailNotFound();
	}

	private function downloadAttribute(int $datatype): void {
		$value = new ca_attribute_values((int)$this->request->getParameter('value_id', pInteger));
		if (!$value->getPrimaryKey()) { $this->detailNotFound(); return; }

		$attribute = new ca_attributes($value->get('attribute_id'));
		$table = Datamodel::getTableName($attribute->get('table_num'));
		$requested_table = $this->request->getParameter('table', pString);
		// Use the stored owner rather than a request-supplied table.
		if (!$attribute->getPrimaryKey() || $table !== 'ca_objects' || ($requested_table && $requested_table !== $table)) {
			$this->detailNotFound();
			return;
		}
		$owner = Datamodel::getInstance($table);
		if (!$owner || !$owner->load((int)$attribute->get('row_id'))) { $this->detailNotFound(); return; }

		$detail = caGetDetailForType($table, $owner->getTypeID());
		if (!$detail) { $this->detailNotFound(); return; }
		$allow = $this->opa_detail_types[$detail]['options']['allowDownloadForMetadataElements'] ?? [];
		$bundle = new ca_metadata_elements($attribute->get('element_id'));
		$bundle_code = $bundle->get('element_code');
		$element = new ca_metadata_elements($value->get('element_id'));
		if (!is_array($allow) || !$bundle_code || !in_array($bundle_code, $allow, true)
			|| (int)$element->get('datatype') !== $datatype || !$this->isReadableDetailRecord($owner, $bundle_code)) {
			$this->detailNotFound();
			return;
		}

		$name = trim((string)$value->get('value_longtext2'));
		if ($datatype === 15) {
			$value->useBlobAsFileField(true);
			$path = $value->getFilePath('value_blob');
			$name = $name ?: _t('downloaded_file');
		} else {
			$value->useBlobAsMediaField(true);
			$version = $this->request->getParameter('version', pString) ?: 'original';
			if (!in_array($version, (array)$value->getMediaVersions('value_blob'), true)) {
				$this->detailNotFound();
				return;
			}
			$path = $value->getMediaPath('value_blob', $version);
			$name = ($name ? pathinfo($name, PATHINFO_FILENAME) : _t('downloaded_file')).'.'.pathinfo((string)$path, PATHINFO_EXTENSION);
		}
		if (!is_string($path) || !is_file($path) || !is_readable($path)) { $this->detailNotFound(); return; }

		$view = new View($this->request, $this->request->getViewsDirectoryPath().'/bundles/');
		$view->setVar('archive_path', $path);
		$view->setVar('archive_name', $name);
		$this->response->addContent($view->render('download_file_binary.php'));
	}
	# -------------------------------------------------------
	# User annotations
	# -------------------------------------------------------
	/**
	 * Returns JSON feed of annotations on an object representation
	 *
	 * Expects the following request parameters:
	 *		representation_id = the id of the ca_object_representations record to display; the representation must belong to the specified object
	 *
	 */
	public function GetAnnotations() {
		$representation_id = $this->request->getParameter('representation_id', pInteger);
		tadlRequireCatalogueRecord($this->request, 'ca_object_representations', $representation_id);
		$t_rep = new ca_object_representations($representation_id);
		if (!$this->canViewAnnotations($t_rep)) {
			return $this->detailNotFound();
		}

		$annotations_raw = array_map(function($v) { $v['locked'] = 1; return $v; }, $t_rep->getAnnotations());
		if($this->request->isLoggedIn()) {
			$t_rep->annotationMode('user');

			$annotations_raw = array_merge($annotations_raw, $t_rep->getAnnotations(array('user_id' => $this->request->getUserID(), 'item_id' => $this->request->getParameter('item_id', pInteger))));
		}
		$annotations = array();

		if (is_array($annotations_raw)) {
			foreach($annotations_raw as $vn_annotation_id => $annotation) {
				$annotations[] = array(
					'annotation_id' => $annotation['annotation_id'],
					'x' => 				caGetOption('x', $annotation, 0, array('castTo' => 'float')),
					'y' => 				caGetOption('y', $annotation, 0, array('castTo' => 'float')),
					'w' => 				caGetOption('w', $annotation, 0, array('castTo' => 'float')),
					'h' => 				caGetOption('h', $annotation, 0, array('castTo' => 'float')),
					'tx' => 			caGetOption('tx', $annotation, 0, array('castTo' => 'float')),
					'ty' => 			caGetOption('ty', $annotation, 0, array('castTo' => 'float')),
					'tw' => 			caGetOption('tw', $annotation, 0, array('castTo' => 'float')),
					'th' => 			caGetOption('th', $annotation, 0, array('castTo' => 'float')),
					'points' => 		caGetOption('points', $annotation, array(), array('castTo' => 'array')),
					'label' => 			caGetOption('label', $annotation, '', array('castTo' => 'string')),
					'description' => 	caGetOption('description', $annotation, '', array('castTo' => 'string')),
					'type' => 			caGetOption('type', $annotation, 'rect', array('castTo' => 'string')),
					'locked' => 		caGetOption('locked', $annotation, '0', array('castTo' => 'string')),
					'options' => 		caGetOption('options', $annotation, array(), array('castTo' => 'array')),
					'key' =>			caGetOption('key', $annotation, null)
				);
			}
		}

		if (is_array($media_scale = $t_rep->getMediaScale('media'))) {
			$annotations[] = $media_scale;
		}

		$this->view->setVar('annotations', $annotations);
		$this->render('Details/ajax_representation_annotations_json.php');
	}
	# -------------------------------------------------------
	/**
	 * Saves annotations to an object representation
	 *
	 * Expects the following request parameters:
	 *		representation_id = the id of the ca_object_representations record to save annotations to; the representation must belong to the specified object
	 *
	 */
	public function SaveAnnotations() {
		// Catalogue annotations, comments and tags are edited in Providence.
		$this->response->addHeader('Cache-Control', 'private, no-store');
		$this->response->setHTTPResponseCode(404, 'Not Found');
	}
	# -------------------------------------------------------
	/**
	 * Returns media viewer help text for display
	 */
	public function ViewerHelp() {
		$this->render('Details/viewer_help_html.php');
	}
	# -------------------------------------------------------
	/**
	 * Generate the URL for the "back to results" link from a browse result item
	 * as an array of path components.
	 */
	public static function getReturnToResultsUrl($po_request) {
		$va_ret = array(
			'module_path' => '',
			'controller' => 'Detail',
			'action' => $po_request->getAction(),
			'params' => array(
				'key'
			)
		);
		return $va_ret;
	}
	# -------------------------------------------------------
	# AJAX media display handlers
	# -------------------------------------------------------
	/**
	 * Returns content for overlay containing details for object representation or attribute values of type "media"
	 *
	 *	Optional parameters:
	 *		display = The type of media_display.conf display configuration to be used (Eg. "detail", "media_overlay"). [Default is "media_overlay"]
	 */
	public function GetMediaOverlay($options=null) {
		$context = $context_str = $this->request->getParameter('context', pString);

		if ($context == 'gallery') {
			$context_info = [
				'table' => 'ca_objects'
			];
		} elseif (!is_array($context_info = $this->opa_detail_types[$context])) {
			throw new ApplicationException(_t('Invalid context %1', $context));
		}
		$o_context = ResultContext::getResultContextForLastFind($this->request, $context_info['table']);

		if (!($pt_subject = Datamodel::getInstance($subject = $context_info['table']))) {
			throw new ApplicationException(_t('Invalid detail type %1', $this->request->getAction()));
		}
		if (!($subject_id = $this->request->getParameter('id', pInteger))) { $subject_id = $this->request->getParameter($pt_subject->primaryKey(), pInteger); }
		if (!$pt_subject->load($subject_id)) {
			throw new ApplicationException(_t('Invalid id %1', $subject_id));
		}

		if (!($display_type = $this->request->getParameter('display', pString))) { $display_type = 'media_overlay'; }
		$options['display'] = $display_type;
		$options['context'] = $context_str;

		$local_options = (isset($this->opa_detail_types[$options['context']]['options']) && is_array($this->opa_detail_types[$options['context']]['options'])) ? $this->opa_detail_types[$options['context']]['options'] : array();
		$options['captionTemplate'] = caGetOption('representationViewerCaptionTemplate', $local_options, false);

		if (!$pt_subject->isReadable($this->request)) {
			throw new ApplicationException(_t('Cannot view media'));
		}
		tadlRequireCatalogueRecord($this->request, $pt_subject->tableName(), $pt_subject->getPrimaryKey());

		$merged_options = array_merge($local_options, $options, ['noOverlay' => true, 'showAnnotations' => (bool)($local_options['enableAnnotations'] ?? false), 'checkAccess' => $this->opa_access_values]);
		if(!empty($merged_options['inline'])){
			$merged_options['noOverlay'] = false;
		}

		$merged_options['resultList'] = tadlCatalogueIDs($this->request, $pt_subject->tableName(), (array)$o_context->getResultList());

		$this->response->addContent(caGetMediaViewerHTML($this->request, caGetMediaIdentifier($this->request), $pt_subject, $merged_options));
	}
	# -------------------------------------------------------
	/**
	 * Return media viewer HTML for use inline on a detail.
	 */
	public function GetMediaInline() {
		$this->GetMediaOverlay(['inline' => true]);
	}
	# -------------------------------------------------------
	/**
	 * Return media viewer data via AJAX callback for viewers that require it.
	 */
	public function GetMediaData() {
		$context = $context_str = $this->request->getParameter('context', pString);

		if (!($display_type = $this->request->getParameter('display', pString))) { $display_type = 'media_overlay'; }

		switch($context) {
			case 'gallery':
			case 'GetMediaInline':
			case 'GetMediaOverlay':
				$context = ['table' => 'ca_objects'];
				break;
			default:
				if(!is_array($context = $this->opa_detail_types[$context])) {
					throw new ApplicationException(_t('Invalid context'));
				}
				break;
		}

		if (!($pt_subject = Datamodel::getInstance($vs_subject = $context['table']))) {
			throw new ApplicationException(_t('Invalid detail type %1', $this->request->getAction()));
		}

		if (!($subject_id = $this->request->getParameter('id', pInteger))) { $subject_id = $this->request->getParameter($pt_subject->primaryKey(), pInteger); }
		if (!$pt_subject->load($subject_id)) {
			throw new ApplicationException(_t('Invalid id %1', $subject_id));
		}

		if (!$pt_subject->isReadable($this->request)) {
			throw new ApplicationException(_t('Cannot view media'));
		}
		tadlRequireCatalogueRecord($this->request, $pt_subject->tableName(), $pt_subject->getPrimaryKey());

		$this->response->addContent(caGetMediaViewerData($this->request, caGetMediaIdentifier($this->request), $pt_subject, ['display' => $display_type, 'context' => $context_str, 'checkAccess' => $this->opa_access_values]));
	}
	# -------------------------------------------------------
	/**
	 * Provide in-viewer search for those that support it (Eg. UniversalViewer)
	 */
	public function SearchMediaData() {
	   $context = $context_str = $this->request->getParameter('context', pString);

		if (!($display_type = $this->request->getParameter('display', pString))) { $display_type = 'media_overlay'; }

		switch($context) {
			case 'gallery':
			case 'GetMediaInline':
			case 'GetMediaOverlay':
				$context = ['table' => 'ca_objects'];
				break;
			default:
				if(!is_array($context = $this->opa_detail_types[$context])) {
					throw new ApplicationException(_t('Invalid context'));
				}
				break;
		}

		if (!($pt_subject = Datamodel::getInstance($vs_subject = $context['table']))) {
			throw new ApplicationException(_t('Invalid detail type %1', $this->request->getAction()));
		}

		if (!($subject_id = $this->request->getParameter('id', pInteger))) { $subject_id = $this->request->getParameter($pt_subject->primaryKey(), pInteger); }
		if (!$pt_subject->load($subject_id)) {
			throw new ApplicationException(_t('Invalid id %1', $subject_id));
		}

		if (!$pt_subject->isReadable($this->request)) {
			throw new ApplicationException(_t('Cannot view media'));
		}
		tadlRequireCatalogueRecord($this->request, $pt_subject->tableName(), $pt_subject->getPrimaryKey());

		$this->response->addContent(caSearchMediaData($this->request, caGetMediaIdentifier($this->request), $pt_subject, ['display' => $display_type, 'context' => $context_str]));
	}
	# -------------------------------------------------------
	/**
	 * Access to sidecar data (primarily used by 3d viewer)
	 * Will only return sidecars that are images (for 3d textures), MTL files (for 3d OBJ-format files) or
	 * binary (for GLTF .bin buffer data)
	 */
	public function GetMediaSidecarData() {
		if (tadlCatalogueRootCode($this->request) !== '') {
			$rows = Datamodel::getInstanceByTableName('ca_object_representations', false)->getDb()->query(
				'SELECT representation_id FROM ca_object_representation_sidecars WHERE sidecar_id = ?', [(int)$this->request->getParameter('sidecar_id', pInteger)]);
			if (!$rows || !$rows->nextRow()) { throw new TadlPublicNotFoundException('Page not found'); }
			tadlRequireCatalogueRecord($this->request, 'ca_object_representations', $rows->get('representation_id'));
		}
		caReturnMediaSidecarData($this->request->getParameter('sidecar_id', pInteger), $this->request->user);
	}
	# -------------------------------------------------------
	/**
	 * Provide in-viewer search for those that support it (Eg. UniversalViewer)
	 */
	public function MediaDataAutocomplete() {
	   $ps_context = $this->request->getParameter('context', pString);

		if (!($ps_display_type = $this->request->getParameter('display', pString))) { $ps_display_type = 'media_overlay'; }

		switch($ps_context) {
			case 'gallery':
			case 'GetMediaInline':
			case 'GetMediaOverlay':
				$va_context = ['table' => 'ca_objects'];
				break;
			default:
				if(!is_array($va_context = $this->opa_detail_types[$ps_context])) {
					throw new ApplicationException(_t('Invalid context'));
				}
				break;
		}

		if (!($pt_subject = Datamodel::getInstance($vs_subject = $va_context['table']))) {
			throw new ApplicationException(_t('Invalid detail type %1', $this->request->getAction()));
		}

		if (!($pn_subject_id = $this->request->getParameter('id', pInteger))) { $pn_subject_id = $this->request->getParameter($pt_subject->primaryKey(), pInteger); }
		if (!$pt_subject->load($pn_subject_id)) {
			throw new ApplicationException(_t('Invalid id %1', $pn_subject_id));
		}

		if (!$pt_subject->isReadable($this->request)) {
			throw new ApplicationException(_t('Cannot view media'));
		}
		tadlRequireCatalogueRecord($this->request, $pt_subject->tableName(), $pt_subject->getPrimaryKey());

		$this->response->addContent(caMediaDataAutocomplete($this->request, caGetMediaIdentifier($this->request), $pt_subject, ['display' => $ps_display_type, 'context' => $this->request->getParameter('context', pString)]));
	}

	private function detailNotFound(): void {
		$this->response->addHeader('Cache-Control', 'private, no-store');
		$this->response->setHTTPResponseCode(404, 'Not Found');
	}

	private function isReadableDetailRecord($record, string $bundle): bool {
		return $record->getPrimaryKey()
			&& tadlCatalogueAllows($this->request, $record->tableName(), $record->getPrimaryKey())
			&& !$record->get('deleted')
			&& in_array((int)$record->get('access'), $this->opa_access_values, true)
			&& $record->isReadable($this->request, $bundle)
			&& (!caACLIsEnabled($record, ['forPawtucket' => true])
				|| $record->checkACLAccessForUser($this->request->user) >= __CA_ACL_READONLY_ACCESS__);
	}

	private function canDownloadRepresentation($owner, $representation, string $version): bool {
		return $this->isReadableDetailRecord($representation, 'media')
			&& caObjectsDisplayDownloadLink($this->request, $owner->getPrimaryKey(), $representation)
			&& in_array($version, (array)caGetAvailableDownloadVersions($this->request,
				$representation->getMediaInfo('media', 'INPUT', 'MIMETYPE')), true);
	}

	private function canViewAnnotations($representation): bool {
		return (bool)($this->opa_detail_types['objects']['options']['enableAnnotations'] ?? false)
			&& $this->isReadableDetailRecord($representation, 'media');
	}
	# -------------------------------------------------------
	/**
	 * Clean up tmp files
	 */
	public function __destruct() {
		if($this->ops_tmp_download_file_path) { @unlink($this->ops_tmp_download_file_path); }
	}
	# -------------------------------------------------------
}
