<?php
/**
 * \REDCap External Module: ExtendedReport
 * Class for properties and methods supporting report extensions.
 * @author Luke Stevens, Murdoch Children's Research Institute
 */
namespace MCRI\ExtendedReports;

use Vanderbilt\REDCap\Classes\Cache\REDCapCache;
use Vanderbilt\REDCap\Classes\Cache\CacheFactory;
use Vanderbilt\REDCap\Classes\Cache\CacheLogger;
use Vanderbilt\REDCap\Classes\Cache\States\DisabledState;
use Vanderbilt\REDCap\Classes\Cache\InvalidationStrategies\ProjectActivityInvalidation;

class Report
{
    protected const DEFAULT_CSV_DELIMITER = ',';
    protected const DEFAULT_CSV_LINE_END = PHP_EOL;
    protected const DEFAULT_ESCAPE_CHAR = '"';
    protected const DEFAULT_DECIMAL_CHAR = '.';
    protected static $csvInjectionChars = array("-", "@", "+", "=");
    protected static $reportAttributeMap = array(
        "rpt-is-sql"=>"is_sql", 
        "rpt-sql-disable-dag-filter"=>"sql_disable_dag_filter", 
        "rpt-sql"=>"sql_query", 
        "rpt-reshape-event"=>"reshape_event", 
        "rpt-reshape-instance"=>"reshape_instance",
        "rpt-disable-rapid-retrieval"=>"disable_rapid_retrieval"
    );
    protected $project_id;
    public $report_id;
    protected $module;
    protected $report_attr = array(); // will be array of values read from the report's record in redcap_reports
    protected $dag_names = array();
    protected $record_labels = array();
    protected $record_lowest_arm = array();
    public $is_extended = false;
    public $is_sql = false;
    public $sql_disable_dag_filter = false;
    public $sql_query = '';
    public $is_reshaped = false;
    public $reshape_event = null;
    public $reshape_instance = null;
    public $disable_rapid_retrieval = false;

    public function __construct($project_id, $report_id, ExtendedReports $module) {
        $this->report_id = $report_id;
        $this->module = $module;
        $this->setProjectId($project_id, $report_id);
        $this->readExtendedAttributes($this->report_id);
    }

    protected function setProjectId($project_id, $report_id=null) {
        if (empty($project_id)) {
            // report id but no project id can happen e.g. on public report page
            $q = $this->module->query("select project_id from redcap_reports where report_id=?", [$this->report_id]);
            while ($result = $q->fetch_assoc($q)) {
                $project_id = $result['project_id'];
            }
            if (empty($_GET['pid'])) $_GET['pid'] = intval($project_id);
        }
        $this->project_id = intval($project_id);
    }

    /**
     * readExtendedAttributes
     * Read any module settings for the specified report id
     */
    protected function readExtendedAttributes($report_id) {
        $this->is_extended = false;
        $rptConfig = $this->module->getSubSettings('report-config', $this->project_id);
        $hasExtConfig = false;
        foreach($rptConfig as $rpt) {
            if ($rpt['report-id']==$report_id) {
                $hasExtConfig = true; break; 
            }
        }
        if (!$hasExtConfig) return;

        // guard against out-of-date config e.g. after project not longitudinal anymore
        global $Proj;
        $p = $Proj ?? new \Project($this->project_id);

        // return the report as having extended attributes if ANY rpt- attributes is not empty 
        // (if all rpt- attrs are empty then not an extended report)
        foreach ($rpt as $attr => $val) {
            if (array_key_exists($attr, static::$reportAttributeMap) && !empty($val)) {
                $this->is_extended = true;
                $instanceVar = static::$reportAttributeMap[$attr];
                switch ($attr) {
                    case 'rpt-is-sql': 
                    case 'rpt-sql-disable-dag-filter': 
                        $val = (bool)$val;
                        break;
                    case 'rpt-sql':
                        $val = rtrim(trim(htmlspecialchars_decode($val, ENT_QUOTES)), ";");
                        break;
                    case 'rpt-reshape-event':
                        if (!$p->longitudinal && !empty($val)) $val = '';
                        break;
                    case 'rpt-reshape-instance':
                        if (!$p->hasRepeatingFormsEvents() && !empty($val)) $val = '';
                        break;
                    case 'rpt-disable-rapid-retrieval':
                        $val = (bool)$val;
                        break;
                    default:
                        break;
                }
                $this->$instanceVar = $val;
            }
        }
        if (!$this->is_sql && empty($this->reshape_event) && empty($this->reshape_instance)) {
            $this->is_extended = false; // if not sql or reshaped then ignore other settings like dag or rapid retrieval
        }
    }

    /**
     * viewReport()
     * Basically a copy of redcap_v13.4.12/DataExport/report_ajax.php but 
     * 1. replacing list ($report_table, $num_results_returned) = DataExport::doReport($_POST['report_id'], 'report', 'html',
     *    with $this->doExtendedReport()
     * 2. Not showing "Total number of records queried
     * 
     * Return HTML content for ajax call to report_ajax.php
     * Will include display content such as: 
     * - export/print buttons
     * - num records returned
     * - html table of results
     */
    public function viewReport() {
        global $Proj, $lang, $user_rights, $enable_plotting, $downloadFilesBtnEnabled;
        
        $report_id = $_POST['report_id'];
        if ($report_id == 'ALL' && $report_id == 'SELECTED') return;

        ## PERFORMANCE: Kill any currently running processes by the current user/session on THIS page
        \System::killConcurrentRequests(1);

        $report_id = intval($report_id); 
        $report = \DataExport::getReports($report_id);
        if (empty($this->report_attr)) $this->readReportAttr($_POST['report_id']);

        // Checks for public reports
        $project_id = \DataExport::getProjectIdFromReportId($report_id);
        $isPublicReport = \DataExport::isPublicReport();
        if ($isPublicReport) {
            if (!defined('PROJECT_ID')) define('PROJECT_ID', $project_id);
            if (!$this->canViewPublic($report)) {
                return;
            }
        }

        $script_time_start = microtime(true);
        
        /**
         * Beginning of code essentially copied from DataExport/report_ajax.php to make the em compatible w rapid caching
         */
        
        ## Rapid Retrieval: Cache salt
        // Generate a form-level access salt for caching purposes: Create array of all forms represented by the report's fields
        if (empty($Proj)) $Proj = new \Project($project_id);
        $reportForms = [];
        foreach ($this->report_attr['fields'] as $thisField) {
            $thisForm = $Proj->metadata[$thisField]['form_name'];
            if (isset($reportForms[$thisForm])) continue;
            $reportForms[$thisForm] = true;
        }
        $reportFormsAccess = ($isPublicReport) ? $reportForms : array_intersect_key($user_rights['forms'], $reportForms);
        // Use some user privileges and pagenum as additional salt for the cache
        $cacheManager = CacheFactory::manager(PROJECT_ID);
        $cacheOptions = [REDCapCache::OPTION_INVALIDATION_STRATEGIES => [ProjectActivityInvalidation::signature($project_id)]];
        $cacheOptions[REDCapCache::OPTION_SALT] = [];
        $cacheOptions[REDCapCache::OPTION_SALT][] = ['dag'=>$user_rights['group_id']];
        if (isset($_GET['pagenum']) && isinteger($_GET['pagenum'])) {
            $cacheOptions[REDCapCache::OPTION_SALT][] = ['pagenum'=>$_GET['pagenum']];
        }
        $reportFormsAccessSalt = [];
        foreach ($reportFormsAccess as $thisForm=>$thisAccess) {
            $reportFormsAccessSalt[] = "$thisForm:$thisAccess";
        }
        $cacheOptions[REDCapCache::OPTION_SALT][] = ['form-rights'=>implode(",", $reportFormsAccessSalt)];
        // If the report has filter logic containing datediff() with today or now, then add more salt since these will cause different results with no data actually changing.
        if (strpos($this->report_attr['limiter_logic'], 'datediff') !== false) {
            list ($ddWithToday, $ddWithNow) = containsDatediffWithTodayOrNow($this->report_attr['limiter_logic']);
            if ($ddWithNow) $cacheManager->setState(new DisabledState());  // disable the cache since will never be used
            elseif ($ddWithToday) $cacheOptions[REDCapCache::OPTION_SALT][] = ['datediff'=>TODAY];
        }
        // If the report has filter logic containing a [user-X] smart variable, then add the USERID to the salt
        if (strpos($this->report_attr['limiter_logic'], '[user-') !== false) {
            $cacheOptions[REDCapCache::OPTION_SALT][] = ['user'=>USERID];
        }
        // If report set to skip rapid retrieval, then add timestamp to the salt so won't be reused
        if ($this->disable_rapid_retrieval) {
            $cacheOptions[REDCapCache::OPTION_SALT][] = ['timestamp'=>NOW];
        }
        // Build dynamic filter options (if any)
        $dynamic_filters = \DataExport::displayReportDynamicFilterOptions($_POST['report_id']);
        // Obtain any dynamic filters selected from query string params
        list ($liveFilterLogic, $liveFilterGroupId, $liveFilterEventId) = \DataExport::buildReportDynamicFilterLogic($_POST['report_id']);
        /*// Total number of records queried
        $totalRecordsQueried = Records::getCountRecordEventPairs();
        // For report A and B, the number of results returned will always be the same as total records queried
        if ($_POST['report_id'] == 'ALL' || ($_POST['report_id'] == 'SELECTED' && (!isset($_GET['events']) || empty($_GET['events'])))) {
            if ($user_rights['group_id'] == '') {
                $num_results_returned = $totalRecordsQueried;
            } else {
                $num_results_returned = Records::getCountRecordEventPairs($user_rights['group_id']);
            }
        }*/
        // Get html report table
        /*list ($report_table, $num_results_returned) = DataExport::doReport($_POST['report_id'], 'report', 'html', false, false, false, false,
                                                        false, false, false, false, false, false, false,
                                                        (isset($_GET['instruments']) ? explode(',', $_GET['instruments']) : array()),
                                                        (isset($_GET['events']) ? explode(',', $_GET['events']) : array()),
                                                        false, false, false, true, true, $liveFilterLogic, $liveFilterGroupId, $liveFilterEventId);*/
        //list($report_table, $num_results_returned) = $this->doExtendedReport('html');
        list ($report_table, $num_results_returned) = $cacheManager->getOrSet([$this, 'doExtendedReport'], ['html', $liveFilterLogic, $liveFilterGroupId, $liveFilterEventId], $cacheOptions);
        
        if ($this->is_sql) {
            $enable_plotting = false; // no Stats & Charts option for sql report
            ?>
            <style type="text/css">
                #exportFormatDialog div:nth-child(1) { display: none; }
                #exportFormatForm table td:nth-child(2) { display: none; } /* hide de-identification options */
                #export_choices_table tr:nth-child(n+3) { display: none; } /* hide export options except CSV Raw/Labels */
                #export_dialog_data_format_options > div:first-of-type { display: none } /* export 0 for grey status */
                #export_dialog_data_format_options > div:nth-of-type(3) { display: none } /* force decimal character */
            </style>
            <?php
        }
        
        // Report B only: If repeating instruments exist, and we're filtering using a repeating instrument, then the row counts can get skewed and be incorrect. This fixes it.
        //if ($_POST['report_id'] == 'SELECTED' && (!isset($_GET['events']) || empty($_GET['events']))) {
        //    $totalRecordsQueried = $num_results_returned;
        //}
        // Check report edit permission
        if (defined("SUPER_USER") && SUPER_USER) {
            $report_edit_access = SUPER_USER;
        } else if (defined("USERID")) {
            $reports_edit_access = \DataExport::getReportsEditAccess(USERID, $user_rights['role_id'], $user_rights['group_id'], $report_id);
            $report_edit_access = in_array($report_id, $reports_edit_access);
        } else {
            $report_edit_access = 0;
        }

        $script_time_total = round(microtime(true) - $script_time_start, 1);
        
        $downloadFilesBtnEnabled = ($user_rights['data_export_tool'] != '0' && \DataExport::reportHasFileUploadFields($report_id));

        // Add JS var to note that we just stored the page in the cache
        if (!$cacheManager->hasCacheMiss()) {
            $cacheTime = CacheFactory::logger(PROJECT_ID)->getLastCacheTimeForProject(PROJECT_ID);
            if ($cacheTime != '') print \RCView::hidden(['id'=>'redcap-cache-time', 'value'=>$cacheTime]);
        }
        
        // Display report and title and other text
        print  	"<div id='report_div' style='margin:0 0 20px;'>" .
			\RCView::div(array('style'=>''),
				\RCView::div(array('class'=>'', 'style'=>'float:left;width:350px;padding-bottom:5px;'),
					(isset($_GET['__report'])
						? \RCView::div(array('class'=>'text-secondary fs12'),
							$lang['custom_reports_02'] .
							\RCView::b(array('style'=>'margin-left:5px;'),
								\User::number_format_user($num_results_returned)
							)
						)
						: \RCView::div(array('class'=>'font-weight-bold'),
							$lang['custom_reports_02'] .
							\RCView::span(array('style'=>'margin-left:5px;color:#800000;font-size:15px;'),
								\User::number_format_user($num_results_returned)
							)
						)
					).
					(isset($_GET['__report']) ? "" :
						\RCView::div(array(),
							''/*$lang['custom_reports_03'] .
							\RCView::span(array('id'=>'records_queried_count', 'style'=>'margin-left:5px;'),
								\User::number_format_user($totalRecordsQueried)
							) .
							(!$longitudinal ? "" :
								\RCView::div(array('class'=>'fs11 mt-1', 'style'=>'color:#999;font-family:tahoma,arial;'),
									$lang['custom_reports_09']
								)
							)*/
						) .
						\RCView::div(array('class'=>'fs11 mt-1 d-print-none', 'style'=>'color:#6f6f6f;'),
							$lang['custom_reports_19']." $script_time_total ".$lang['control_center_4469']
						)
					)
				) .
				\RCView::div(array('class'=>'d-print-none', 'style'=>'float:left;'),
					// Buttons: Stats, Export, Print, Edit
					(isset($_GET['__report']) ?
						// Public report buttons
						\RCView::div(array(),
							// Download Report Files
							(!($user_rights['data_export_tool'] != '0' && $downloadFilesBtnEnabled) ? '' :
								\RCView::button(array('class'=>'hidden download-files-btn report_btn jqbuttonmed fs12 text-successrc', 'onclick'=>"window.location.href = '".APP_PATH_SURVEY_FULL."?__report={$_GET['__report']}&__passthru=".urlencode("DataExport/file_export_zip.php")."'+getLiveFilterUrl();"),
									'<i class="fa-solid fa-circle-down"></i> ' .$lang['report_builder_220']
								)
							)
						)
						:
						// Private report buttons
						\RCView::div(array(),
							// Public link
							(!($report['is_public'] && $user_rights['user_rights']&& $GLOBALS['reports_allow_public'] > 0) ? "" :
								\RCView::a(array('href'=>($report['short_url'] == "" ? APP_PATH_WEBROOT_FULL.'surveys/index.php?__report='.$report['hash'] : $report['short_url']), 'target'=>'_blank', 'class'=>'text-primary fs12 nowrap me-3 ms-1 align-middle'),
									'<i class="fas fa-link"></i> ' .$lang['dash_35']
								)
							) .
							// Stats & Charts button
							(!$user_rights['graphical'] || !$enable_plotting ? '' :
								\RCView::button(array('class'=>'report_btn jqbuttonmed', 'onclick'=>"window.location.href = '".APP_PATH_WEBROOT."DataExport/index.php?pid=".PROJECT_ID."&report_id={$report_id}&stats_charts=1'+getInstrumentsListFromURL()+getLiveFilterUrl();", 'style'=>'color:#800000;font-size:12px;'),
									'<i class="fas fa-chart-bar"></i> ' .$lang['report_builder_78']
								) .
                                \RCView::SP
							) .
							// Export Data button
							($user_rights['data_export_tool'] == '0' ? '' :
								\RCView::button(array('class'=>'report_btn jqbuttonmed', 'onclick'=>"showExportFormatDialog('{$report_id}');", 'style'=>'color:#000066;font-size:12px;'),
									'<i class="fas fa-file-download"></i> ' .$lang['report_builder_48']
								)
							) .
                            // Download Report Files
							(!($user_rights['data_export_tool'] != '0' && $downloadFilesBtnEnabled) ? '' :
								\RCView::button(array('class'=>'hidden download-files-btn report_btn jqbuttonmed fs12 text-successrc', 'onclick'=>"window.location.href = '".APP_PATH_WEBROOT."DataExport/file_export_zip.php?pid=".PROJECT_ID."&report_id={$report_id}'+getInstrumentsListFromURL()+getLiveFilterUrl();"),
                                    '<i class="fa-solid fa-circle-down"></i> ' .$lang['report_builder_220']
                                ) .
                                \RCView::SP
                            ) .
							// Print link
							\RCView::button(array('class'=>'report_btn jqbuttonmed', 'onclick'=>"$('div.dataTables_scrollBody, div.dataTables_scrollHead').css('overflow','visible');$('.DTFC_Cloned').hide();setProjectFooterPosition();window.print();", 'style'=>'font-size:12px;'),
								\RCView::img(array('src'=>'printer.png', 'style'=>'height:12px;width:12px;')) . $lang['custom_reports_13']
							) .
							\RCView::SP .
							(($report_id == 'ALL' || $report_id == 'SELECTED' || !$user_rights['reports'] || (is_numeric($report_id) && !$report_edit_access)) ? '' :
								// Edit report link
								\RCView::button(array('class'=>'report_btn jqbuttonmed', 'onclick'=>"window.location.href = '".APP_PATH_WEBROOT."DataExport/index.php?pid=".PROJECT_ID."&report_id={$report_id}&addedit=1';", 'style'=>'font-size:12px;'),
									'<i class="fas fa-pencil-alt fs10"></i> ' .$lang['custom_reports_14']
								)
							)
						)
					) .
					// Dynamic filters (if any)
					$dynamic_filters
				) .
				\RCView::div(array('class'=>'clear'), '')
			) .
			// Report title
			\RCView::div(array('id'=>'this_report_title', 'style'=>'margin:10px 0 '.($report['description'] == '' ? '8' : '0').'px;padding:5px 3px;color:#800000;font-size:18px;font-weight:bold;'),
				// Title
				\REDCap::filterHtml($report['title'])
			) .
			// Report description (if has one)
			($report['description'] == '' ? '' : 
				\RCView::div(array('id'=>'this_report_description', 'style'=>'max-width:1100px;padding:5px 3px;line-height:15px;'),
					\Piping::replaceVariablesInLabel(\REDCap::filterHtml($report['description']))
				) .
				// Output the JavaScript to display all Smart Charts on the page
				\Piping::outputSmartChartsJS()
			) .
			// Report table
			$report_table .
		"</div>";
    }

    protected function canViewPublic($report) {
        global $Proj, $secondary_pk, $custom_record_label;
        // Make sure user has access to this report if viewing inside a project
        if (isset($report['report_id'])) {
            $report_id = $report['report_id']; 
        } else {
            return false;
        }
        $noAccess = false;
        if ($report['is_public'] != '1') {
            // If viewing a public report link that is no longer set as "public", return error message
            $noAccess = true;
        } else {
            $reports = \DataExport::getReports($report_id);
            // List of fields to verify if field is phi
            $fields = $reports['fields'];
            foreach ($fields as $field_name) {
                if ($Proj->metadata[$field_name]['field_phi'] == '1') {
                    $noAccess = true;
                    break;
                }
            }
            // If using Custom Record Label/Secondary Unique Field, return error if any of those fields are identifiers
            if ($noAccess == false && in_array($Proj->table_pk, $fields) && trim($secondary_pk.$custom_record_label) != '') {
                if ($Proj->metadata[$secondary_pk]['field_phi'] == '1') {
                    // Secondary Unique Field is an Identifier
                    $noAccess = true;
                } elseif (trim($custom_record_label) != '') {
                    // Get the variables in $custom_record_label and then check if any are Identifiers
                    $custom_record_label_fields = array_unique(array_keys(getBracketedFields($custom_record_label, true, true, true)));
                    foreach ($custom_record_label_fields as $field_name) {
                        if ($Proj->metadata[$field_name]['field_phi'] == '1') {
                            $noAccess = true;
                            break;
                        }
                    }
                }
            }
        }
        return !$noAccess;
    }

    /**
     * @deprecated 2.5.0 Replaced with convertExportFile() 
     * 
     * exportReport($extendedAttributes)
     * 
     * OK - this is a bit complicated!
     * 
     * Rather than having to basically recreate (and maintain!) a copy of DataExport/data_export_ajax.php ...
     * 
     * > we have intercepted the client's post to redcap_vx.y.z/DataExport/data_export_ajax.php 
     * > we know the report requested has "extended properties" (is custom sql, needs reshaping etc.)
     * > only CSV requests handled this way - stats package files remain unmodified
     * 
     * NOW
     * > do a behind-the scenes post to the same script to get the report to run unmodified
     *   - for an sql report this just produces an empty result
     *   - for an ordinary report we will get the unmodified csv file
     *   - need to pass through a param in $_GET so as to not end up here again in an infinite loop!
     * > capture the title and content html for the export dialog and determine the reslut file doc id
     * > SQL report:
     *   - run the SQL report and get the CSV output - a new file
     * > Extended Report
     *   - read the data from the regular file
     *   - apply selected extended processing and generate reshaped CSV output in a new file
     * > replace the file doc id in the html content with the new file's id
     * > return title and content to client, now containing the new file id in the download link
     */
    public function exportReport() {
        global $Proj, $lang;
        
        $sslVerify = !($this->module->getSystemSetting('override-curl-verify')=='1');
        $url = APP_PATH_WEBROOT_FULL."redcap_v".REDCAP_VERSION."/DataExport/data_export_ajax.php?pid=".$Proj->project_id."&xml_metadata_options=&extended_report_hook_bypass=1";
        $timeout = null;
        $content_type = 'application/x-www-form-urlencoded';
        $basic_auth_user_pass = '';

        $cookieString = '';
        foreach ($_COOKIE as $key => $value) {
            $cookieString.=\REDCap::escapeHtml($key)."=".\REDCap::escapeHtml($value)."; ";
        }

        $params = array();
        foreach ($_POST as $key => $value) {
            $params[\REDCap::escapeHtml($key)] = \REDCap::escapeHtml($value);
        }

        $liveFilterLogic = $liveFilterGroupId = $liveFilterEventId = "";
        if (isset($_POST['live_filters_apply']) && $_POST['live_filters_apply'] == 'on') {
            list ($liveFilterLogic, $liveFilterGroupId, $liveFilterEventId) = \DataExport::buildReportDynamicFilterLogic($_POST['report_id']);
            foreach ($_GET as $key => $value) {
                $key = $this->module->escape($key);
                $value = $this->module->escape($value);
                if (starts_with($key, 'lf')) $url .= "&$key=".urlencode($value); // pass live filter info to curl call
            }
        }

        $params['redcap_csrf_token'] = $this->module->getCSRFToken();
        $param_string = http_build_query($params, '', '&');

        $curlpost = curl_init();
        curl_setopt($curlpost, CURLOPT_SSL_VERIFYPEER, $sslVerify);
        curl_setopt($curlpost, CURLOPT_VERBOSE, 0);
        curl_setopt($curlpost, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($curlpost, CURLOPT_AUTOREFERER, true);
        curl_setopt($curlpost, CURLOPT_MAXREDIRS, 10);
        curl_setopt($curlpost, CURLOPT_URL, $url);
        curl_setopt($curlpost, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($curlpost, CURLOPT_CUSTOMREQUEST, "POST");
        curl_setopt($curlpost, CURLOPT_POSTFIELDS, $param_string);
        if (defined("PROXY_HOSTNAME") && !empty(PROXY_HOSTNAME)) curl_setopt($curlpost, CURLOPT_PROXY, PROXY_HOSTNAME); // If using a proxy
        if (defined("PROXY_USERNAME_PASSWORD") && !empty(PROXY_USERNAME_PASSWORD)) curl_setopt($curlpost, CURLOPT_PROXYUSERPWD, PROXY_USERNAME_PASSWORD); // If using a proxy
        curl_setopt($curlpost, CURLOPT_FRESH_CONNECT, 1); // Don't use a cached version of the url
        if (is_numeric($timeout)) {
            curl_setopt($curlpost, CURLOPT_CONNECTTIMEOUT, $timeout); // Set timeout time in seconds
        }

        curl_setopt($curlpost, CURLOPT_COOKIE, $cookieString);

        $response = curl_exec($curlpost);
        $info = curl_getinfo($curlpost);

        if (isset($info['http_code']) && ($info['http_code'] == 404 || $info['http_code'] == 407 || $info['http_code'] >= 500)) $response = "{title:'{$lang['global_01']}',content:'$response'}";

        $dialog = \json_decode($response, true)?:[];
        $dialog_title = (array_key_exists('title',$dialog)) ? $dialog['title'] : $lang['global_01'];
        $dialog_content = (array_key_exists('content',$dialog)) ? $dialog['content'] : $response;

        /******************************************************************************
         * Extract the doc id of the generated file (e.g. containing non-reshaped data)
         ******************************************************************************/
        $pattern = (\REDCap::versionCompare(REDCAP_VERSION, '13.0.0', '>='))
            ? "\?pid={$Proj->project_id}&amp;route=FileRepositoryController:download&amp;id=(\d+)\">"
            : "FileRepository\/file_download.php\?pid={$Proj->project_id}&amp;id=(\d+)\">";
        $matches = array();
        $match = preg_match("/$pattern/", $dialog_content, $matches);
        
        if ($match) {
            $doc_id = (count($matches)>0) ? $matches[1] : false;
            /******************************************************************************
             * Generate a replacement file with sql results or data reshaped etc.
             ******************************************************************************/

            // Save defaults for CSV delimiter and decimal character
            $csvDelimiter = (isset($_POST['csvDelimiter']) && \DataExport::isValidCsvDelimiter($_POST['csvDelimiter'])) ? \REDCap::escapeHtml($_POST['csvDelimiter']) : ",";
            \UIState::saveUIStateValue('', 'export_dialog', 'csvDelimiter', $csvDelimiter);
            if ($csvDelimiter == 'tab') $csvDelimiter = "\t";
            $decimalCharacter = isset($_POST['decimalCharacter']) ? \REDCap::escapeHtml($_POST['decimalCharacter']) : '';
            \UIState::saveUIStateValue('', 'export_dialog', 'decimalCharacter', $decimalCharacter);

            list($data_content, $num_records_returned) = $this->doExtendedReport($_POST['export_format'], $liveFilterLogic, $liveFilterGroupId, $liveFilterEventId, $doc_id, $csvDelimiter, $decimalCharacter); 

            $sql = "select docs_name from redcap_docs where docs_id = ?";
            $q = $this->module->query($sql, [$doc_id]);
            $csv_filename = $q->fetch_assoc($q)['docs_name'];

            $data_content = trim($data_content);
            $data_edoc_id = \DataExport::storeExportFile($csv_filename, $data_content, true, false);

            if ($data_edoc_id>0) {
                // replace original doc id for download/sendit links with new doc id
                $dialog_content = str_replace("&amp;id=$doc_id","&amp;id=$data_edoc_id",$dialog_content);
                $dialog_content = str_replace("displaySendItExportFile($doc_id);","displaySendItExportFile($data_edoc_id);",$dialog_content);
                \REDCap::logEvent('External Module: Extended Reports',"Extended properties applied to report output doc_id=$doc_id: new doc_id=$data_edoc_id");
            } else {
                $data_edoc_id = false;
            }
        } else {
            $data_edoc_id = false;
        }
        if ($data_edoc_id === false) {
            if (empty(trim($dialog_content))) {
                $dialog_content = "<p style='color:red'>The raw data for this export could not be downloaded, therefore it could not be reshaped.</p><p>This problem can be caused by a server configuration issue. Ask your administrator to select the option relating to \"internal certificate verification\" in the system-level settings for the \"Extended Reports\" external module.";
            } else if ($match) {
                $dialog_content = "<p style='color:red'>An error occurred in processing the extended properties of this report. The file for download is unmodified.</p>".$dialog_content;
            } else {
                $dialog_content = "<p style='color:red'>An error occurred when exporting this report internally in its standard form, prior to applying the extended properties.</p>".$dialog_content;
            }
        }

        header('Content-Type: application/json');
        print \json_encode_rc(array('title'=>$dialog_title, 'content'=>$dialog_content));
    }

    /**
     * convertExportFile()
     * 
     * Replaces exportReport() from v2.5.0...
     * > export of unreshaped report has occurred and download dialog content has been returned to client
     * > on dialogopen we hide the download link and show a spinner
     * > we have grabbed the download link/docid and done an ajax request
     * > we now need to generate a new file with the sql results or reshaped content ...
     * > ... and return a new download link/doc_id to the client, then replace spinner with download icon
     */
    public function convertExportFile(int $original_doc_id, string $export_format, string $csv_delimiter, string $decimal_character, string $liveFilterLogic, string $liveFilterGroupId, string $liveFilterEventId) {
        list($data_content, $num_records_returned) = $this->doExtendedReport($export_format, $liveFilterLogic, $liveFilterGroupId, $liveFilterEventId, $original_doc_id, $csv_delimiter, $decimal_character); 

        if (empty($data_content) && $num_records_returned===0) return $original_doc_id; // original export is empty and hence so is reshaped, don't generate new empty file

        $sql = "select docs_name from redcap_docs where docs_id = ?";
        $q = $this->module->query($sql, [$original_doc_id]);
        $csv_filename = $q->fetch_assoc($q)['docs_name'];

        $data_content = trim($data_content);
        $data_edoc_id = \DataExport::storeExportFile($csv_filename, $data_content, true, false);

        if ($data_edoc_id>0) {
            \REDCap::logEvent('External Module: Extended Reports',"Extended properties applied to report output doc_id=$original_doc_id: new doc_id=$data_edoc_id");
            return $data_edoc_id;
        } else {
            throw new \Exception('Could not store converted export file');
        }
    }

    public function readReportAttr($report_id) {
        $sql = 'select r.*, group_concat(f.field_name order by f.field_order) as fields from redcap_reports r inner join redcap_reports_fields f on r.report_id=f.report_id where r.report_id=? ';
        $q = $this->module->query($sql, [intval($report_id)]); 
        $this->report_attr = $q->fetch_assoc();
        $fields = explode(',',$this->report_attr['fields']);
        $this->report_attr['fields'] = $fields;
    }

    public function doExtendedReport($format, $liveFilterLogic='', $liveFilterGroupId='', $liveFilterEventId='', $doc_id=null, $csvDelimiter=null, $decimalCharacter=null) {
        global $Proj;
        $Proj = $Proj ?? new \Project($this->project_id);
        $Proj->loadEventsForms(); // ensure full initialisation in db
        $csvDelimiter = (empty($csvDelimiter)) ? \UIState::getUIStateValue('', 'export_dialog', 'csvDelimiter') : $csvDelimiter;
        $csvDelimiter = (empty($csvDelimiter)) ? static::DEFAULT_CSV_DELIMITER : $csvDelimiter;
        $decimalCharacter = (empty($decimalCharacter)) ? \UIState::getUIStateValue('', 'export_dialog', 'decimalCharacter') : $decimalCharacter;
        $decimalCharacter = (empty($decimalCharacter)) ? static::DEFAULT_DECIMAL_CHAR : $decimalCharacter;

        if (empty($this->report_attr)) $this->readReportAttr($_POST['report_id']);

        $rows = array();
        if ($this->is_sql) {
            list($rows, $headers, $hasSplitCbOrInstances) = $this->doSqlReport();
            $this->report_attr['combine_checkbox_values'] = 1;
        } else {
            // when concatenating or selecting specific instances then force combine checkboxes (no obvious way to show otherwise!)
            if ($this->reshape_instance!=='cols') {
                $this->report_attr['combine_checkbox_values'] = 1;
            }
            list($rows, $headers, $hasSplitCbOrInstances) = $this->doReshapedReport($format, $liveFilterLogic, $liveFilterGroupId, $liveFilterEventId, $doc_id);
        }

        if (is_array($rows)) {
            $num_results_returned = count($rows);
        } else {
            $this->module->log($rows);
            $num_results_returned = 0;
        }
        $return_content = '';

        if ($format=='html') {
            $report_table = $table_header = $table_body = '';
            if ($num_results_returned === 0) {
                $report_table='<table id="report_table" class="dataTable cell-border" style="table-layout:fixed;margin:0;font-family:Verdana;font-size:11px;"><thead><tr></tr></thead><tbody><tr class="odd"><td style="color:#777;border:1px solid #ccc;padding:10px 15px !important;" colspan="0">No results were returned</td></tr></tbody></table>';
            } else {
                $numThRows = ($hasSplitCbOrInstances /*&& $this->report_attr['report_display_header']!=='VARIABLE'*/) ? 2 : 1;
                $report_table = "<table id='report_table' class='dataTable cell-border' style='table-layout:fixed;margin:0;font-family:Verdana;font-size:11px;'>";
                $table_header = "<thead>";
                for ($headerRow=1; $headerRow<=$numThRows; $headerRow++) {
                    $table_header .= "<tr>";
                    foreach($headers as $th) {
                        $table_header .= $this->makeTH($th, $headerRow, $numThRows);
                    }
                    $table_header .= "</tr>";
                }
                $table_header .= "</thead>";
                
                $table_body = "<tbody>";
                for ($i=0; $i<count($rows); $i++) {
                    $rowclass = ($i%2) ? 'even' : 'odd';
                    $table_body .= "<tr class=\"$rowclass\">";
                    foreach ($rows[$i] as $fieldIdx => $td) {
                        if ($headers[$fieldIdx]['instance_count']>0 && $this->reshape_instance==='cols') {
                            // for split instances $td will be an array of instance values (array of arrays for checkboxes)
                        } else {
                            $td = [$td];
                        }
                        foreach ($td as $thisTd) {
                            if (($headers[$fieldIdx]['is_repeating_event'] || $headers[$fieldIdx]['is_repeating_form']) &&
                                    (starts_with($this->reshape_instance, 'conc_'))) {
                                $thisFieldValue = [$thisTd]; // already run individual instance values through $this->makeOutputValue()
                            } else {
                                $thisFieldValue = $this->makeOutputValue($thisTd, $headers[$fieldIdx], 'html', $decimalCharacter);
                            }
                            foreach ($thisFieldValue as $thisValue) {
                                $table_body .= $this->makeTD($thisValue, $headers[$fieldIdx]);
                            }
                        }
                    }
                    $table_body .= "</tr>";
                }
                $table_body .= "</body>";
            }
            $return_content = $report_table.$table_header.$table_body.'</table>';

        } else if ($format=='csv' || $format=='csvraw' || $format=='csvlabels') { 
            $return_content = ""; // If no results will return empty CSV with no headers (follows pattern of regular data exports)
            if ($num_results_returned > 0) {
                // api calls (format csv) have independent raw/label options for headers and values  
                $valFormat = ($format=='csv' && isset($_POST['rawOrLabel']) && $_POST['rawOrLabel']==='label') ? 'csvlabels' : $format; 
                $hdrFormat = ($format=='csv' && isset($_POST['rawOrLabelHeaders']) && $_POST['rawOrLabelHeaders']==='label') ? 'csvlabels' : $format; 
                foreach($headers as $th) {
                    foreach ($this->makeExportColTitles($th, $hdrFormat) as $thisColTitle) {
                        $return_content .= $this->makeCsvValue($thisColTitle, $decimalCharacter, $csvDelimiter).$csvDelimiter;
                    }
                }
                $return_content = rtrim($return_content, $csvDelimiter).static::DEFAULT_CSV_LINE_END;
                
                foreach ($rows as $row) {
                    foreach ($row as $fldIdx => $td) {
                        $thisField = $headers[$fldIdx];
                        if ($thisField['instance_count']>0 && $this->reshape_instance==='cols') {
                            // for split instances $td will be an array of instance values (array of arrays for checkboxes)
                            foreach ($td as $thisInstanceTd) {
                                $thisFieldValue = $this->makeOutputValue($thisInstanceTd, $thisField, $valFormat, $decimalCharacter);
                                foreach ($thisFieldValue as $thisValue) {
                                    $return_content .= $this->makeCsvValue($thisValue, $decimalCharacter, $csvDelimiter).$csvDelimiter;
                                }
                            }
                        } else {
                            if (($thisField['is_repeating_event'] || $thisField['is_repeating_form']) &&
                                    (starts_with($this->reshape_instance, 'conc_'))) {
                                $thisFieldValue = [$td]; // already run individual instance values through $this->makeOutputValue()
                            } else {
                                $thisFieldValue = $this->makeOutputValue($td, $thisField, $valFormat, $decimalCharacter, $csvDelimiter);
                            }
                            foreach ($thisFieldValue as $thisValue) {
                                $return_content .= $this->makeCsvValue($thisValue, $decimalCharacter, $csvDelimiter).$csvDelimiter;
                            }
                        }
                    }
                    $return_content = substr($return_content, 0, -1).static::DEFAULT_CSV_LINE_END; // rtrim($return_content, $csvDelimiter).static::DEFAULT_CSV_LINE_END; don't do rtrim because it removes ALL trailing delimiters, not just the last
                }
            }

        } else if ($format=='json') { 
            $content = array(); // If no results will return empty array (follows pattern of regular data exports)
            if ($num_results_returned > 0) {
                foreach ($rows as $row) {
                    $rowObj = new \stdClass();
                    foreach ($row as $field => $value) {
                        $fieldName = $headers[$field]['field_name'];

                        if (isset($_POST['rawOrLabel']) && $_POST['rawOrLabel']=='label') {
                            $thisFieldValue = $this->makeOutputValue($value, $headers[$field], 'csvlabels', $decimalCharacter);
                            foreach ($thisFieldValue as $thisValue) {
                                $value .= $thisValue;
                            }

                        }

                        $rowObj->$fieldName = $value;
                    }
                    $content[] = $rowObj;
                }
            }

            $return_content = \json_encode($content);
            
        } else if ($format=='xml') { 
            $indent = '    ';
            $return_content = '<?xml version="1.0" encoding="UTF-8" ?>'.PHP_EOL.'<records>';
            
            if ($num_results_returned > 0) { // If no results will return empty records node (follows pattern of regular data exports)
                foreach ($rows as $row) {
                    $return_content .= PHP_EOL.$indent.'<item>';
                    foreach ($row as $field => $value) {
                        $fieldName = $headers[$field]['field_name'];
                        $return_content .= PHP_EOL.$indent.$indent."<$fieldName>";
                        $return_content .= PHP_EOL.$indent.$indent.$indent."<![CDATA[$value]]>";
                        $return_content .= PHP_EOL.$indent.$indent."</$fieldName>";
                    }
                    $return_content .= PHP_EOL.$indent.'</item>';
                }
            }
            $return_content = trim($return_content).'</records>';
        }

        $output[] = trim($return_content);
        $output[] = $num_results_returned;
        return $output;
    }

    protected function doSqlReport() {
        global $Proj,$user_rights;
        
        $sql = $this->sql_query;
        $sql = \Piping::pipeSpecialTags($sql, $this->project_id); // user and misc tags will work
        if (!preg_match("/^select\s/i", $sql)) {
            return array('Not a select query', 0);
		}

        $filteredRows = array();
        $headers = array();
        $output = array();

        try {
            $result = $this->module->query($sql,[]);
        } catch (\Exception $ex) {
            $output[] = $ex->getMessage();
            $output[] = 0;
            return $output;
        }
        
        if ($result) {
            $finfo = $result->fetch_fields();
            $includesPk = false;
            foreach ($finfo as $f) {
                list($fName, $fLabel) = explode('$',$f->name,2);
                if ($fName==$Proj->table_pk) $includesPk = true;
                if (!isset($fLabel) && array_key_exists($fName, $Proj->metadata) && is_null($fLabel)) {
                    $fLabel = $this->truncateLabel($Proj->metadata[$fName]['element_label']);
                }
                $headers[] = array(
                    'field_name'=>$fName,
                    'element_label'=>$fLabel,
                    'instance_count'=>0
                );
            }

            if ($includesPk && $user_rights['group_id'] && !$this->sql_disable_dag_filter) {
                // if sql query includes pk field then filter by user's DAG
                $recordFilter = array();
                $redcap_data = method_exists('\REDCap', 'getDataTable') ? \REDCap::getDataTable($Proj->project_id) : "redcap_data";
                $result1 = $this->module->query("select distinct record from $redcap_data where project_id=? and field_name='__GROUPID__' and `value`=?",[$Proj->project_id,$user_rights['group_id']]);
                while($row = $result1->fetch_assoc()){
                    $recordFilter[] = $row['record'];
                }
                $result1->free();
            } else {
                $recordFilter = false;
            }

            while($row = $result->fetch_assoc()){
                if (!$recordFilter || (is_array($recordFilter) && in_array($row[$Proj->table_pk], $recordFilter))) {
                    $filteredRows[] = array_values($row);
                }
            }
            $result->free();
        }
        return array($filteredRows, $headers, false);
    }

    protected function doReshapedReport($format, $liveFilterLogic='', $liveFilterGroupId='', $liveFilterEventId='', $doc_id=null) {
        global $Proj, $user_rights;

        if (defined('USERID') && empty($user_rights)) { // e.g. api exports
            $user_rights = $this->module::getUserRights(USERID)[USERID]; // patched version of REDCap::getUserRights()
        }
        $isPublicReport = \DataExport::isPublicReport();
        $this->readReportAttr($this->report_id);

        if (is_null($doc_id)) {
            // no doc_id provided - read unreshaped data
            $report_data = self::getReport($this->report_id, $format, $liveFilterLogic, $liveFilterGroupId, $liveFilterEventId); // note \REDCap::getReport() does not work for superusers when impersonating
        } else {
            $pk_field = \REDCap::getRecordIdField();
            $pk_field_index = array_search($pk_field, $this->report_attr['fields']);
            if ($pk_field_index===false || (!is_null($this->reshape_instance) && $this->report_attr['report_display_include_repeating_fields'] == 0)) {
                // can't reshape to row-per-record from csv files that do not contain record id field or redcap_repeat_instrument/instance columns
                // have to rerun the report from scratch (which takes longer than just re-obtaining report data from csv file)
                $report_data = self::getReport($this->report_id, $format, $liveFilterLogic, $liveFilterGroupId, $liveFilterEventId);
            } else {
                // doc_id provided - read export data from file and convert to 'array' return format
                $report_data = $this->getReportDataFromFile($doc_id, $format);
            }
        }
        // work our what our reshaped colmns are and thereby the way to reference the report data array for each reshaped row
        $headers = $params = array();
        $eventUniqueNames = \REDCap::getEventNames(true);

        $efResult = $this->module->query("select count(*) as num_filter_events from redcap_reports_filter_events where report_id=?",[$this->report_id]);
        $num_filter_events = $efResult->fetch_assoc()['num_filter_events'];

        $sql = 'select r.report_id, r.project_id, ea.arm_id, ea.arm_name, em.event_id, em.descrip, ';
        $sql .= ($num_filter_events > 0) ? 'if(rfe.event_id is null,0,1) ' : '1 ';
        $sql .= 'as in_filter, ef.form_name, rf.field_name, rf.field_order, m.element_type
            from redcap_reports r
            inner join redcap_events_arms ea on r.project_id=ea.project_id
            inner join redcap_events_metadata em on ea.arm_id=em.arm_id ';

        if ($Proj->longitudinal) {
            $sql .= 'inner join redcap_events_forms ef on em.event_id=ef.event_id ';
            $params[] = $this->report_id;
        } else {
             // n.b. some non-longitudinal projects may not have all forms included in redcap_event_forms, so simulating a complete listing in subquery
             $params[] = intval($Proj->firstEventId);
             $params[] = intval($Proj->project_id);
             $params[] = $this->report_id;
             $sql .= 'inner join (select distinct(form_name), ? as event_id from redcap_metadata where project_id=?) ef on em.event_id=ef.event_id ';
        }
        $sql .= 'inner join redcap_metadata m on r.project_id=m.project_id and ef.form_name=m.form_name
            inner join redcap_reports_fields rf on r.report_id=rf.report_id and m.field_name=rf.field_name ';
        if ($num_filter_events > 0) {
            $sql .= 'inner join redcap_reports_filter_events rfe on r.report_id=rfe.report_id and em.event_id=rfe.event_id ';
        }
        $sql .= 'where r.report_id=? and rf.limiter_group_operator is null ';
        if ($this->reshape_event=='ef') {
            // order columns by arm then event then field
            $sql .= 'order by ea.arm_num, em.day_offset, em.event_id, rf.field_order';
        } else if ($this->reshape_event=='fe') {
            // order columns by field then arm then event
            $sql .= 'order by rf.field_order, ea.arm_num, em.day_offset, em.event_id';
        } else {
            // no events - repeating instances only
            $sql .= 'order by rf.field_order';
        }
        
        $columnsResult = $this->module->query($sql, $params);
        $hasSplitCbOrInstances = false;
        $pkIncluded = false;
        $viewOnlyVars = array();

        while($thisHdr = $columnsResult->fetch_assoc()){
            if ($thisHdr['field_name']==\REDCap::getRecordIdField()) {
                if ($pkIncluded) {
                    continue; // don't duplicate if collapsing across arms
                } else {
                    $pkIncluded = true;
                }
            }

            $thisHdr['unique_name'] = $eventUniqueNames[$thisHdr['event_id']];
            $thisHdr['element_label'] = $Proj->metadata[$thisHdr['field_name']]['element_label'];
            if ($thisHdr['field_name'] == $thisHdr['form_name'].'_complete') {
                $thisHdr['element_label'] = $Proj->forms[$thisHdr['form_name']]['menu'].' '.$thisHdr['element_label']; // "Form Name Complete?"
            }

            // handle non-combined checkbox and instance columns here
            if ($thisHdr['element_type']=='checkbox' && !$this->report_attr['combine_checkbox_values']) {
                $hasSplitCbOrInstances = true;

                // add horrible missing value checkbox columns - would be soooo much nicer if we applied a selected missing code to all checkbox cols...
                $thisHdr['subvalues'] = $this->getChoices($thisHdr['field_name']);
            } else {
                $thisHdr['subvalues'] = array();
            }

            // handle instance columns here
            $thisHdr['is_repeating_event'] = $Proj->isRepeatingEvent($thisHdr['event_id']);
            $thisHdr['is_repeating_form'] = $Proj->isRepeatingForm($thisHdr['event_id'], $Proj->metadata[$thisHdr['field_name']]['form_name']);
            $thisHdr['instance_count'] = 0;
            if ($thisHdr['is_repeating_event'] || $thisHdr['is_repeating_form']) {
                $hasSplitCbOrInstances = $hasSplitCbOrInstances || $this->reshape_instance==='cols';
                $instrumentKey = ($thisHdr['is_repeating_form']) ? $Proj->metadata[$thisHdr['field_name']]['form_name'] : '';
                $fieldMaxInstance = 0;
                foreach ($report_data as $thisRec) {
                    if (
                        array_key_exists('repeat_instances', $thisRec) &&
                        array_key_exists($thisHdr['event_id'], $thisRec['repeat_instances']) &&
                        array_key_exists($instrumentKey, $thisRec['repeat_instances'][$thisHdr['event_id']]) 
                    ) {
                        $thisRecMaxInstance = intval(array_key_last($thisRec['repeat_instances'][$thisHdr['event_id']][$instrumentKey]));
                    } else {
                        $thisRecMaxInstance = 1; // placeholder for instance if none yet created
                    }
                    $fieldMaxInstance = ($thisRecMaxInstance > $fieldMaxInstance) ? $thisRecMaxInstance : $fieldMaxInstance;
                }
                $thisHdr['instance_count'] = $fieldMaxInstance;
            }

            if ($isPublicReport) {
                $thisHdr['view_rights'] = 1;
                $thisHdr['export_rights'] = 2;
            } else {
                $formViewRights = $user_rights['forms'][$thisHdr['form_name']];
                $thisHdr['view_rights'] = method_exists('\UserRights', 'convertToLegacyDataViewingRights') ? \UserRights::convertToLegacyDataViewingRights($formViewRights) : $formViewRights;
                $thisHdr['export_rights'] = $user_rights['forms_export'][$thisHdr['form_name']];
            }
            if ($format=='html' && $thisHdr['export_rights']==0 && $thisHdr['view_rights']>0) {
                // fields on forms with view-only permissions (no export) will not be present in the output of doReport() 
                // record here and do separate data read below
                $viewOnlyVars[$thisHdr['field_name']] = 0; 
            }

            $isPhi = $Proj->metadata[$thisHdr['field_name']]['field_phi'];

            if (
                $thisHdr['field_name'] == $Proj->table_pk ||                     // always include record id even if user has no view/export rights to first form
                ($format=='html') || // && $thisHdr['view_rights']>0) || no form view handled in report view rendering (cols greyed out)  // user has read/edit access to field's form
                ($format!='html' && $thisHdr['export_rights']==1) ||            // user has full export rights to field's form
                ($format!='html' && $thisHdr['export_rights']==2 && !$isPhi) || // user has deid export rights to field's form but this is not a phi field
                ($format!='html' && $thisHdr['export_rights']==3 && !$isPhi) )  // user has remove phi export rights to field's form but this is not a phi field
            {
                $headers[] = $thisHdr; // field included as column in report or export
            }
        }

        // include dag header if selected for report
        $dagPos = false;
        if (count($report_data)>0 && $this->report_attr['output_dags']) { // find the position of the DAG col
            $eId = key($report_data[key($report_data)]);
            $row1Data = (is_numeric($eId)) ? $report_data[key($report_data)][$eId] : array();
            $dagPos = (array_key_exists('redcap_data_access_group', $row1Data)) ? array_search('redcap_data_access_group', array_keys($row1Data)) : false;
            if ($dagPos !== false) {
                $dagHeader = array(
                    'report_id' => $this->report_id,
                    'event_id' => $Proj->firstEventId,
                    'field_name' => 'redcap_data_access_group',
                    'instance_count' => 0,
                    'subvalues' => array()
                );
                array_splice($headers, $dagPos, 0, array($dagHeader));
                $this->dag_names = array();
                $dagIdToUN = \REDCap::getGroupNames(true);
                $dagIdToLbl = \REDCap::getGroupNames(false);
                foreach ($dagIdToUN as $id => $un) {
                    $this->dag_names[$un] = $dagIdToLbl[$id];
                }
            }
        }

        // include survey identifier and timestamps headers if selected for report
        if (count($report_data)>0 && $this->report_attr['output_survey_fields']) {
            $sidHeader = array(
                'report_id' => $this->report_id,
                'event_id' => $Proj->firstEventId,
                'field_name' => 'redcap_survey_identifier',
                'instance_count' => 0,
                'subvalues' => array()
            );
            array_splice($headers, ($dagPos)?2:1, 0, array($sidHeader));

            $eId = key($report_data[key($report_data)]);
            $row1Data = (is_numeric($eId)) ? $report_data[key($report_data)][$eId] : array();
            $timestampCols = array_filter(array_keys($row1Data), function($c) { return \ends_with($c, '_timestamp'); } );
            
            // add ts header before first occurrence of field from each survey form
            foreach ($timestampCols as $tsCol) {
                $tsColForm = str_replace('_timestamp', '', $tsCol);
                foreach ($headers as $hdrIdx => $hdr) {
                    if ($hdr['form_name']==$tsColForm && $hdr['field_name']!==$Proj->table_pk) {
                        $tsHeader = array(
                            'report_id' => $this->report_id,
                            'arm_id' => $hdr['arm_id'], // use the same arm/event/repeat/permission settings as the field found from the survey
                            'arm_name' => $hdr['arm_name'],
                            'event_id' => $hdr['event_id'],
                            'descrip' => $hdr['descrip'],
                            'unique_name' => $eventUniqueNames[$hdr['event_id']],
                            'in_filter' => $hdr['in_filter'],
                            'field_name' => $tsCol,
                            'form_name' => $tsColForm,
                            'element_label' => 'Survey Timestamp', // not in lang file - hardcoded
                            'subvalues' => array(),
                            'is_repeating_event' => $hdr['is_repeating_event'],
                            'is_repeating_form' => $hdr['is_repeating_form'],
                            'instance_count' => $hdr['instance_count'],
                            'view_rights' => $hdr['view_rights'],
                            'export_rights' => $hdr['export_rights']
                        );
                        array_splice($headers, $hdrIdx, 0, array($tsHeader));
                        break;
                    }
                }
            }
        }

        if (count($viewOnlyVars) > 0) {
            // read data for view only vars and merge into array from doReport()
            $viewOnlyData = \REDCap::getData([
                'return_format' => 'array',
                'records' => array_keys($report_data),
                'fields' => array_keys($viewOnlyVars)
            ]);

            foreach ($report_data as $rptRecord => $rptRecL1) {
                if (!array_key_exists($rptRecord, $viewOnlyData)) continue;
                if (array_key_exists('repeat_instances', $viewOnlyData[$rptRecord]) && !array_key_exists('repeat_instances', $rptRecL1)) $rptRecL1['repeat_instances'] = $viewOnlyData[$rptRecord]['repeat_instances'];
                foreach ($rptRecL1 as $l1Key => $l1Val) {
                    if ($l1Key=='repeat_instances') {
                        foreach ($l1Val as $rptEvt => $rptFrm) {
                            if (!array_key_exists($rptRecord, $viewOnlyData)) continue;
                            if (!array_key_exists('repeat_instances', $viewOnlyData[$rptRecord])) continue;
                            if (!array_key_exists($rptEvt, $viewOnlyData[$rptRecord]['repeat_instances'])) continue;
                            foreach ($rptFrm as $frm => $inst) {
                                if (!array_key_exists($frm, $viewOnlyData[$rptRecord]['repeat_instances'][$rptEvt])) continue;
                                foreach ($inst as $n => $instflds) {
                                    if (!array_key_exists($n, $viewOnlyData[$rptRecord]['repeat_instances'][$rptEvt][$frm])) continue;
                                    foreach ($viewOnlyVars as $viewOnlyVar => $maxInstances) {
                                        if ($n>$maxInstances) $viewOnlyVars[$viewOnlyVar] = $n;
                                        if (!array_key_exists($viewOnlyVar, $viewOnlyData[$rptRecord]['repeat_instances'][$rptEvt][$frm][$n])) continue;
                                        $report_data[$rptRecord]['repeat_instances'][$rptEvt][$frm][$n][$viewOnlyVar] = $viewOnlyData[$rptRecord]['repeat_instances'][$rptEvt][$frm][$n][$viewOnlyVar];
                                    }
                                }
                            }
                        }
                    } else {
                        // l1Key is an event id
                        if (!array_key_exists($rptRecord, $viewOnlyData)) continue;
                        if (!array_key_exists($l1Key, $viewOnlyData[$rptRecord])) continue;
                        foreach (array_keys($viewOnlyVars) as $viewOnlyVar) {
                            if (!array_key_exists($viewOnlyVar, $viewOnlyData[$rptRecord][$l1Key])) continue;
                            $report_data[$rptRecord][$l1Key][$viewOnlyVar] = $viewOnlyData[$rptRecord][$l1Key][$viewOnlyVar];
                        }
                    }
                }
            }

            // add max instance count into $headers for repeating data
            foreach ($headers as $h => $thisHdr) {
                if (array_key_exists('instance_count', $thisHdr) && 
                    array_key_exists($thisHdr['field_name'], $viewOnlyVars) &&
                    ($thisHdr['is_repeating_event'] || $thisHdr['is_repeating_form']) ) 
                {
                    $headers[$h]['instance_count'] = $viewOnlyVars[$thisHdr['field_name']];
                }
            }
        }

        // make the reshaped rows
        $rows = array();
        foreach (array_keys($report_data) as $returnRecord) {
            if (is_null($returnRecord) || $returnRecord=='') continue;
            $thisRow = array();

            foreach ($headers as $thisHeader) {
                if ($thisHeader['is_repeating_event'] || $thisHeader['is_repeating_form']) {
                    // loop through instance data incrementing instance id until found all 
                    // there may be gaps in the instance number sequence if some have been deleted
                    switch ($this->reshape_instance) {
                        case 'conc_space': $sep = ' '; break;
                        case 'conc_comma': $sep = ','; break;
                        case 'conc_pipe': $sep = '|'; break;
                        default: $sep = ''; break;
                    }
                    $instrumentKey = ($thisHeader['is_repeating_form']) ? $thisHeader['form_name'] : '';
                    $thisHdrInstances = $report_data[$returnRecord]['repeat_instances'][$thisHeader['event_id']][$instrumentKey] ?? array();

                    if ($this->reshape_instance=='first') {
                        $key = array_key_first($thisHdrInstances);
                        $thisRow[] = $thisHdrInstances[$key][$thisHeader['field_name']] ?? '';
                    } else if ($this->reshape_instance=='last') {
                        $key = array_key_last($thisHdrInstances);
                        $thisRow[] = $thisHdrInstances[$key][$thisHeader['field_name']] ?? '';
                    } else {
                        $thisRecValue = ($this->reshape_instance==='cols') ? array() : '';
                        for ($i = 1; $i <= $thisHeader['instance_count']; $i++) {
                            if (array_key_exists($i, $thisHdrInstances)) {
                                $iData = $thisHdrInstances[$i];
                                $thisInstanceValue = $iData[$thisHeader['field_name']] ?? '';
                                switch ($this->reshape_instance) {
                                    case 'cols':
                                        $thisRecValue[] = $thisInstanceValue; // separate col for each instance
                                        break;
                                    case 'min':
                                        if ($thisHeader['element_type']=='checkbox') {
                                            $thisRecValue = ''; // checkbox field instances have no min
                                        } else {
                                            if (is_numeric($thisInstanceValue)) {
                                                $thisInstanceValue = (float)$thisInstanceValue;
                                            }
                                            if (is_numeric($thisRecValue)) {
                                                $thisRecValue = (float)$thisRecValue;
                                            }
                                            $thisRecValue = ($thisRecValue==='' || $thisInstanceValue < $thisRecValue) ? $thisInstanceValue : $thisRecValue;
                                        }
                                        break;
                                    case 'max':
                                        if ($thisHeader['element_type']=='checkbox') {
                                            $thisRecValue = ''; // checkbox field instances have no max
                                        } else {
                                            if (is_numeric($thisInstanceValue)) {
                                                $thisInstanceValue = (float)$thisInstanceValue;
                                            }
                                            if (is_numeric($thisRecValue)) {
                                                $thisRecValue = (float)$thisRecValue;
                                            }
                                            $thisRecValue = ($thisRecValue==='' || $thisInstanceValue > $thisRecValue) ? $thisInstanceValue : $thisRecValue;
                                        }
                                        break;
                                    case 'conc_space':
                                    case 'conc_comma':
                                    case 'conc_pipe':
                                        $thisInstanceOutput = $this->makeOutputValue($thisInstanceValue, $thisHeader, $format);
                                        $thisRecValue .= ((empty($thisInstanceOutput))?'':$thisInstanceOutput[0]).$sep;
                                        break;
                                    default:
                                        $thisRecValue = '';
                                        break;
                                }
                            } else {
                                if ($thisHeader['element_type']=='checkbox' && !$this->report_attr['combine_checkbox_values']) {
                                    $emptyCbTd = array();
                                    foreach(array_values($thisHeader['subvalues']) as $sv) {
                                        $emptyCbTd[$sv] = '';
                                    }
                                    $thisInstanceValue = $emptyCbTd;
                                } else {
                                    $thisInstanceValue = '';
                                }
                                if ($this->reshape_instance==='cols') {
                                    $thisRecValue[] = $thisInstanceValue;
                                } else {
                                    $thisRecValue .= $thisInstanceValue;
                                }
                            }
                        }
                        $thisRow[] = ($this->reshape_instance==='cols') ? $thisRecValue : rtrim($thisRecValue,$sep);
                    }
                } else {
                    if ($thisHeader['field_name'] == $Proj->table_pk) {
                        $thisRow[] = $returnRecord;
                    } else if (
                        array_key_exists($thisHeader['event_id'], $report_data[$returnRecord]) && 
                        array_key_exists($thisHeader['field_name'], $report_data[$returnRecord][$thisHeader['event_id']])
                       ) {
                        $thisRow[] = $report_data[$returnRecord][$thisHeader['event_id']][$thisHeader['field_name']]; // an array for split checkboxes
                    } else {
                        if ($thisHeader['element_type']=='checkbox' && !$this->report_attr['combine_checkbox_values']) {
                            $emptyCbTd = array();
                            foreach(array_values($thisHeader['subvalues']) as $sv) {
                                $emptyCbTd[$sv] = '';
                            }
                            $thisRow[] = $emptyCbTd;
                        } else {
                            $thisRow[] = '';
                        }
                    }
                }
            }

            $rows[] = $thisRow;
        }
        if ($format=='html') {
            $this->record_labels = array();
            $this->record_lowest_arm = array();
            $reportRecordsByArm = \Records::getRecordListPerArm($this->project_id, array_keys($report_data), null, true);
            $crlByArm = \Records::getCustomRecordLabelsSecondaryFieldAllRecords(array_keys($report_data),false,'all'); // all arms
            foreach ($reportRecordsByArm as $armNum => $armRecs) {
                foreach ($armRecs as $rec) {
                    if (!array_key_exists($rec, $this->record_lowest_arm)) {
                        // record home page link to record's lowest-numbered arm 
                        $this->record_lowest_arm[$rec] = $armNum;
                    }
                    if (array_key_exists($armNum, $crlByArm) && array_key_exists($rec, $crlByArm[$armNum])) {
                        $recArmLbl = $crlByArm[$armNum][$rec];
                        if (!array_key_exists($rec, $this->record_labels) || !in_array($recArmLbl, $this->record_labels[$rec])) {
                            $this->record_labels[$rec][$armNum] = $crlByArm[$armNum][$rec];
                        }
                    }
                }
            }
        }
        return array($rows, $headers, $hasSplitCbOrInstances);
    }

    /**
     * getReportDataFromFile()
     * Read export csv file contents and convert to return format 'array' form
     * @param int $doc_id
     * @param string $export_format
     * @return array
     */
    protected function getReportDataFromFile(int $doc_id, string $export_format): array {
        global $edoc_storage_option, $Proj;

        if (!($export_format==='csvraw' || $export_format==='csvlabels')) {
            throw new \Exception ("Unexpected export format ".$this->module->escape($export_format));
        }

        $return_array = array();

        // this code similar to SendIt::renderDownloadPage for reading stored file contents
        $sql = "SELECT d.docs_id, em.stored_name, em.doc_name, em.doc_size, em.gzipped
                FROM redcap_docs d
                INNER JOIN redcap_docs_to_edocs de USING(docs_id)
                INNER JOIN redcap_edocs_metadata em USING(doc_id)
                WHERE d.docs_id=? AND d.project_id=? and d.export_file=1";
        $result = $this->module->query($sql, [$doc_id, $this->project_id]);

        if (db_num_rows($result)) {
            // Set file attributes in array
            $row = db_fetch_assoc($result);
            $stored_name = $row['stored_name'];
            $doc_name = $row['doc_name'];
            $doc_size = $row['doc_size'];
            $gzipped = $row['gzipped'];
        } else {
            throw new \Exception('doc id not found');
        }

        // copy the export file from where its stored to a temp file
        $temp_copy = APP_PATH_TEMP . $stored_name;

        if ($edoc_storage_option == '0' || $edoc_storage_option == '3') {
            // Retrieve from EDOC_PATH location (LOCAL STORAGE)
            $stored_file = EDOC_PATH . \Files::getLocalStorageSubfolder($this->project_id, true) . $stored_name;
            if (!copy($stored_file, $temp_copy)) {
                throw new \Exception ("Failed to copy stored file to temp path");
            }

        } elseif ($edoc_storage_option == '2') {
            // S3
            try {
                $s3 = \Files::s3client();
                $object = $s3->getObject(array('Bucket'=>$GLOBALS['amazon_s3_bucket'], 'Key'=>$stored_name, 'SaveAs'=>$temp_copy));
            } catch (\Aws\S3\Exception\S3Exception $e) {
                throw new \Exception ("Failed to copy S3 stored file to temp path");
            }

        } elseif ($edoc_storage_option == '4') {
            // Azure
            $blobClient = new \AzureBlob();
            $file_content = $blobClient->getBlob($stored_name);
            file_put_contents($temp_copy, $file_content);

        } elseif ($edoc_storage_option == '5') {
            // Google
            $googleClient = \Files::googleCloudStorageClient();
            $bucket = $googleClient->bucket($GLOBALS['google_cloud_storage_api_bucket_name']);
            $googleClient->registerStreamWrapper();
            $contents = file_get_contents('gs://'.$GLOBALS['google_cloud_storage_api_bucket_name'].'/'.($GLOBALS['google_cloud_storage_api_use_project_subfolder'] ? $this->project_id.'/': '').$stored_name);
            file_put_contents($temp_copy, $contents);

        } elseif ($edoc_storage_option == '1') {
            //Download using WebDAV
            if (!include APP_PATH_WEBTOOLS . 'webdav/webdav_connection.php') throw new \Exception("ERROR: Could not read the file \"".APP_PATH_WEBTOOLS."webdav/webdav_connection.php\"");
            $wdc = new \WebdavClient();
            $wdc->set_server($webdav_hostname);
            $wdc->set_port($webdav_port); $wdc->set_ssl($webdav_ssl);
            $wdc->set_user($webdav_username);
            $wdc->set_pass($webdav_password);
            $wdc->set_protocol(1); //use HTTP/1.1
            $wdc->set_debug(false);
            if (!$wdc->open()) {
                throw new \Exception("{$lang['global_01']}{$lang['colon']} {$lang['sendit_39']}");
            }
            $http_status = $wdc->get($webdav_path . $stored_name, $contents); //$contents is produced by webdav class
            $wdc->close();
            file_put_contents($temp_copy, $contents);
        }

        // GZIP decode the file (if is encoded)
        if ($gzipped) {
            list ($contents, $nothing) = gzip_decode_file(file_get_contents($temp_copy));
            file_put_contents($temp_copy, $contents);
        }


        $csv_array = \FileManager::readCSV($temp_copy, null, 'auto'); // auto-detect delimiter from original doc

        if (empty($csv_array)) return array();
        
        // convert to assoc array with field names as headers, not labels (which may not be unique, e.g. "Complete?")
        $csv_array_assoc = array(); //\FileManager::csvToAssociativeArray($csv_array);
		$header_row = array_shift($csv_array);
		foreach($csv_array as $row) {
            if (count($header_row) != count($row)) continue; // Make sure have same number of elements
			//$csv_array_assoc[] = array_combine($headers, $row); // can't array_combine because duplicate column headers get collapsed
            $assoc = array();
            foreach ($header_row as $index => $header) {
                while (array_key_exists($header, $assoc)) {
                    $header .= " ";
                }
                $assoc[$header] = $row[$index];
            }
            $csv_array_assoc[] = $assoc;
		}

        $pk_field = \REDCap::getRecordIdField();
        $pk_field_index = array_search($pk_field, $this->report_attr['fields']);

        if ($export_format==='csvlabels') {
            $is_raw = false;
            $event_key = 'Event Name';
            $instrument_key = 'Repeat Instrument';
            $instance_key = 'Repeat Instance';
            $cb_separator = '(choice=';
            $events = ($Proj->longitudinal) ? array_flip(\REDCap::getEventNames(false, false, null)) : null;
            $forms = array();
            foreach ($Proj->metadata as $field) {
                if (!empty($field['form_menu_description'])) {
                    $forms[$field['form_menu_description']] = $field['form_name'];
                }
            }
        } else {
            $is_raw = true;
            $event_key = 'redcap_event_name';
            $instrument_key = 'redcap_repeat_instrument';
            $instance_key = 'redcap_repeat_instance';
            $cb_separator = '___';
        }
        
        foreach ($csv_array_assoc as $idx => $row) {
            $this_record = array_values($row)[$pk_field_index];

            if (isset($row[$event_key])) { 
                // longitudinal
                if ($is_raw) {
                    $this_event_id = \REDCap::getEventIdFromUniqueEvent($row[$event_key]);
                } else {
                    $this_event_id = $events[$row[$event_key]];
                }
                unset($row[$event_key]);
            } else {
                $this_event_id = $Proj->firstEventId;
            }

            // convert checkboxes from col-per-choice to array, ensuring the single combined field for checkbox stays in its place
            $converted_row = array();
            foreach ($row as $field_name => $field_value) {
                if (str_contains($field_name, $cb_separator)) {
                    list($cb_name, $cb_val) = explode($cb_separator, $field_name); // cbvar___1 => cbvar[1] / "CB Var (choice=1)" => "CB Var"[1]
                    $cb_val = trim($cb_val, ')');
                    if (!is_array($row[$cb_name])) {
                        $row[$cb_name] = array();
                    }
                    $converted_row[$cb_name][$cb_val] = $field_value;
                } else {
                    $converted_row[$field_name] = $field_value;
                }
            }

            $this_repeat_instrument = null;
            $this_repeat_instance = null;
            if (isset($converted_row[$instance_key])) {
                if ($converted_row[$instance_key] > 0) {
                    $this_repeat_instance = $converted_row[$instance_key];
                    if ($is_raw) {
                        $this_repeat_instrument = $converted_row[$instrument_key];
                    } else {
                        $this_repeat_instrument = $forms[$converted_row[$instrument_key]];
                    }
                }
                unset($converted_row[$instrument_key]);
                unset($converted_row[$instance_key]);
            }
            
            $this_row = array();
            if ($is_raw) {
                $this_row = $converted_row;
            } else {
                foreach ($this->report_attr['fields'] as $fidx => $field_name) {
                    if ($fidx >= count($converted_row)) break; // quit once reached fields only used for filter/sort
                    $this_row[$field_name] = array_values($converted_row)[$fidx]; 
                }
            }
            
            if (!empty($this_repeat_instance)) {
                $return_array[$this_record]['repeat_instances'][$this_event_id][$this_repeat_instrument][$this_repeat_instance] = $this_row;
            } else {
                $return_array[$this_record][$this_event_id] = $this_row;
            }
        }

        // Now remove file from temp directory
        unlink($temp_copy);

        return $return_array;
    }

    protected function makeTH($th, $thRow, $numThRows) {
        if ($thRow>1 && count($th['subvalues'])===0 && $th['instance_count']===0) return '';
        global $Proj;
        $headerCell = '';

        if ($thRow===1) {
            $headerCell = $this->makeReportColTitle($th, $numThRows);
        } else {
            if ($th['instance_count'] > 0) {
                for ($i=1; $i <= $th['instance_count']; $i++) {
                    if (count($th['subvalues'])===0) {
                        // instance of field other than checkbox
                        $headerCell .= "<th><div class=\"mr-3\">#$i</div></th>";
                    } else {
                        // instance of checkbox
                        $headerCell .= $this->makeCheckboxHeaders($th, $i);
                    }
                }
            } else {
                // non-repeating checkbox row 2 - choice label / varname + value
                $headerCell .= $this->makeCheckboxHeaders($th);
            }
        }
        return $headerCell;
    }

    protected function makeReportColTitle($th, $numThRows, $raw=false) {
        global $Proj, $user_rights;
        $fldName = \REDCap::filterHtml((is_array($th))?$th['field_name']:(string)$th);
        $inst = $colspan = $rowspan = $noAccess = '';

        if ($raw) {
            $title = $fldName;
        } else if ($this->is_sql) {
            if (is_null($th['element_label'])) {
                $title = $fldName;
            } else {
                $title = $this->truncateLabel($th['element_label'])."<div class=\"rpthdr\">".$th['field_name']."</div>";
            }
        } else {
            if ($this->report_attr['report_display_header']==='VARIABLE') { 
                $title = $fldName; 
            } else if ($fldName==='redcap_data_access_group') {
                global $lang;
                $title = $lang['global_78'];
            } else if ($fldName==='redcap_survey_identifier') {
                $title = 'Survey Identifier'; // not in lang file - hardcoded e.g. in Records::getData()
            } else if ($fldName===\REDCap::getRecordIdField()) {
                // collapsing by event, so event/arm info not relevant for pk field
                $title = $this->truncateLabel(\REDCap::filterHtml($th['element_label']));
            } else {
                $evtLabel = '';
                if ($Proj->longitudinal) $evtLabel .= \REDCap::filterHtml($th['descrip']);
                if ($Proj->multiple_arms) $evtLabel .= ' '.\REDCap::filterHtml($th['arm_name']);
                $evtLabel = "<span style=\"color:#800000;\">$evtLabel</span>";
                $fldLabel = $this->truncateLabel(\REDCap::filterHtml($th['element_label']));

                if ($this->reshape_event=='ef') {
                    $title = "$evtLabel<br>$fldLabel";
                } else if ($this->reshape_event=='fe') {
                    $title = "$fldLabel<br>$evtLabel";
                } else {
                    $title = $fldLabel;  // instances only, no events
                }
            }
            if ($th['is_repeating_event'] || $th['is_repeating_form']) {
                switch ($this->reshape_instance) {
                    case 'first': $inst .= '(first)'; break;
                    case 'last':  $inst .= '(last)'; break;
                    case 'min':   $inst .= '(min)'; break;
                    case 'max':   $inst .= '(max)'; break;
                    default: $inst = ''; break;
                }
            }
            switch ($this->report_attr['report_display_header']) {
                case 'VARIABLE':
                case 'LABEL': 
                    $title .= " $inst"; break;
                default:
                    $title .= "<div class=\"rpthdr\">$fldName $inst</div>"; break;
            }
            if ($this->reshape_instance=='cols' && ($th['is_repeating_event'] || $th['is_repeating_form'])) {
                if (count($th['subvalues']) == 0) {
                    $colspan = " colspan=".$th['instance_count'];
                } else {
                    $colspan = " colspan=".($th['instance_count']*count($th['subvalues']));
                }
            } else {
                $colspan = (count($th['subvalues']) > 0) ? " colspan=".count($th['subvalues']) : '';
            }
            $rowspan = ($numThRows > 1 && count($th['subvalues']) == 0 && $th['instance_count'] == 0) ? " rowspan=2" : "";
            
            // If user does not have form-level access to this field's form
            if ($th['view_rights'] == '0') {
                $noAccess = 'class="form_noaccess"';
            } else {
                $noAccess = '';
            }
        }
        return "<th $colspan $rowspan $noAccess><div class=\"mr-3\">$title</div></th>";;
    }

    protected function makeExportColTitles($th, $format) {
        global $Proj;
        $colTitles = array();
        $varNames = array();
        if ($this->is_sql) {
            $evt = '';
            $sep = '';
            $th['element_label'] = $th['element_label'] ?? $th['field_name'];
            $th['element_label'] = strip_tags($th['element_label']);
        } else if ($format=='csvlabels') {
            $evt = ($Proj->multiple_arms) ? strip_tags($th['descrip'].' '.$th['arm_name']) : strip_tags($th['descrip']);
            $sep = ' ';
        } else {
            $evt = $th['unique_name'];
            $sep = '.';
        }
        if ($th['element_type']=='checkbox' && !$this->report_attr['combine_checkbox_values']) {
            foreach ($th['subvalues'] as $thsv_val => $thsv_lbl) {
                if ($format=='csvlabels') {
                    $varNames[] = $this->truncateLabel(strip_tags($th['element_label']))." (choice=".strip_tags($thsv_lbl).")";
                } else {
                    $varNames[] = $th['field_name'].'___'.$thsv_val;
                }
            }
        } else {
            if ($format=='csvlabels') {
                $varNames[] = $this->truncateLabel(strip_tags($th['element_label']));
            } else {
                $varNames[] = $th['field_name'];
            }
        }

        if ($th['instance_count'] > 0 && $this->reshape_instance==='cols') {
            $colCount = $th['instance_count'];
            if ($th['is_repeating_event']) {
                $pattern =  "|e|$sep|i|$sep|v|";
            } else { // is_repeating_form
                $pattern =  ($Proj->longitudinal) ? "|e|$sep|v|$sep|i|" : "|v|$sep|i|";
            }
        } else {
            $colCount = 1;
            if (!$Proj->longitudinal || $th['field_name'] == $Proj->table_pk) {
                $pattern =  "|v|";
            } else {
                $pattern =  "|e|$sep|v|";
            }
        }
        for ($i=1; $i <= $colCount; $i++) {
            foreach ($varNames as $vn) {
                $instanceDisplay = ($format=='csvlabels') ? "#$i" : "$i";
                $thisTitle = $pattern;
                $thisTitle = str_replace('|e|',$evt,$thisTitle);
                $thisTitle = str_replace('|v|',$vn,$thisTitle);
                $thisTitle = str_replace('|i|',$instanceDisplay,$thisTitle);
                if ($vn==='redcap_data_access_group' || $vn==='redcap_survey_identifier') $thisTitle = trim($thisTitle, $sep);
                $colTitles[] = $thisTitle;
            }
        }
        return $colTitles;
    }
        
    protected function makeCheckboxHeaders($th, $instance=0) {
        $inst = ($instance>0) ? "#$instance" : "";
        $headers = '';
        $choices = $this->getChoices($th['field_name']);
        foreach (array_keys($th['subvalues']) as $thsv) {
            switch ($this->report_attr['report_display_header']) {
                case 'VARIABLE':
                    $title = "<div class=\"rpthdr\">".$th['field_name']."___$thsv</div>"; break;
                case 'LABEL': 
                    $title = $this->truncateLabel($choices[$thsv]); break;
                default: // BOTH
                    $title = $this->truncateLabel($choices[$thsv]) . "<div class=\"rpthdr\">".$th['field_name']."___$thsv</div>"; break;
            }
            $headers .= $this->makeReportColTitle("$inst $title", 2, true);
        }
        return $headers;
    }

    /**
     * makeOutputValue($value, $fieldName, $outputFormat, $decimalCharacter=null, $delimiter=null)
     * @param mixed $value A string or array of values
     * @param array $header Name of the field
     * @param string $outputFormat view or export format, typically html, csv, csvraw, csvlabels
     * @param string $decimalCharacter Override default decimal character (.)
     * @param string $delimiter Override default delimiter character (,)
     * @return Array $return Array of values: single element/value except for non-combined checkboxes
     */
    protected function makeOutputValue(mixed $value, array $header, string $outputFormat, ?string $decimalCharacter=null, ?string $delimiter=null) {
        global $Proj, $user_rights;
        $fieldName = $header['field_name'];
        $decimalCharacter = $decimalCharacter ?? static::DEFAULT_DECIMAL_CHAR;
        $delimiter = $delimiter ?? static::DEFAULT_CSV_DELIMITER;
        if (ends_with($fieldName, '_timestamp')) {
            $userDateFormat = \DateTimeRC::get_user_format_full(); // Get user's datetime format (e.g., M-D-Y_24, D.M.Y_12)
            switch (lower(substr($userDateFormat, 0, 1))) {
                case 'm': $valType = 'datetime_mdy'; break;
                case 'd': $valType = 'datetime_dmy'; break;
                default: $valType = 'datetime_ymd'; break;
            }
            $field = array(
                'field_name' => $fieldName,
                'element_type' => 'text',
                'element_validation_type' => $valType
            );
        } else {
            $field = $Proj->metadata[$fieldName];
        }
        
        if ($fieldName==$Proj->table_pk) {
            $outValue = $this->makePkDisplay($value, $outputFormat);
        } else if ($fieldName=='redcap_event_name') { // no reshaping of events
            $outValue = $this->makeEventDisplay($value);
        } else if ($fieldName=='redcap_repeat_instrument') { // no reshaping of instances
            $outValue = $this->makeRptFormDisplay($value);
        } else if ($fieldName=='redcap_repeat_instance') { // no reshaping of instances
            $outValue = $this->makeInstanceDisplay($value);
        } else if ($fieldName=='redcap_data_access_group') { 
            $outValue = $this->makeDAGDisplay($value, $outputFormat, $decimalCharacter, $delimiter);
        } else if ($header['view_rights'] == '0') {
            $outValue = (is_array($value)) ? array_fill_keys(array_keys($value), "-") : "-"; // User has no rights to view this field
        } else if (in_array($field['element_type'], array("advcheckbox", "radio", "select", "checkbox", "dropdown", "sql", "yesno", "truefalse"))) {
            $outValue = $this->makeChoiceDisplay($value, $fieldName, $outputFormat, $decimalCharacter, $delimiter);
        } else if ($field['element_type']==='notes' || $field['element_type']==='textarea') {
            $outValue = $this->makeTextDisplay($value, $fieldName, '', $outputFormat, $decimalCharacter);
        } else if ($field['element_type']==='file') {
            $outValue = $this->makeFileDisplay($value, $fieldName, $outputFormat);
        } else if ($field['element_type']==='text') {
            $ontologyOption = $field['element_enum'];
            if ($ontologyOption!=='' && preg_match('/^\w+:\w+$/', $ontologyOption)) {
                // ontology fields are text fields with an element enum like "BIOPORTAL:ICD10"
                list($ontologyService, $ontologyCategory) = explode(':',$ontologyOption,2);
                $outValue = $this->makeOntologyDisplay($value, $ontologyService, $ontologyCategory, $outputFormat);
            } else {
                // regular text fields have null element_enum
                $outValue = $this->makeTextDisplay($value, $fieldName, $field['element_validation_type'], $outputFormat, $decimalCharacter);
            }
        } else {
            $outValue = $value;
        }
        $outValue = (is_array($outValue)) ? $outValue : [$outValue];
        foreach ($outValue as $ovi => $ov) {
            switch ($outputFormat){
                case 'html': 
                    $outValue[$ovi] = $ov; // \REDCap::filterHtml($ov);
                    break;
                case 'csv':
                case 'csvraw':
                case 'csvlabels':
                    $outValue[$ovi] = $ov; // $this->makeCsvValue($ov, $decimalCharacter, $delimiter);
                    break;
                default:
                    break;
            }
        }
        return $outValue;
    }

    protected function makeTD(mixed $value, array $header) {
        $value = \REDCap::filterHtml($value ?? '');
        if ($header['view_rights'] == '0') {
            return "<td class='form_noaccess'>$value</td>";
        }
        if ($header['element_type']=='file') {
            $value = str_replace('removed=','onclick=',$value);
        }
        return "<td>$value</td>";
    }

    /**
     * makeCsvValue(mixed $value, $decimalCharacter="", $delimiter="")
     * @param mixed $value A string or array of values
     * @param string $decimalCharacter Override default decimal character (.)
     * @param string $delimiter Override default delimiter character (,)
     * @return mixed $return string or array matching $value escaped for csv safety
     */
    protected function makeCsvValue($value, $decimalCharacter="", $delimiter="") {
        $delimiter = ($delimiter==="") ? static::DEFAULT_CSV_DELIMITER : $delimiter;
        $decimalCharacter = ($decimalCharacter==="") ? static::DEFAULT_DECIMAL_CHAR : $decimalCharacter;

        if (is_array($value)) {
            $returnValue = array();
            foreach ($value as $arrayval) {
                $returnValue[] = $this->makeCsvValue($arrayval, $decimalCharacter, $delimiter);
            }
        } else {
            $returnValue = '';
            $value = trim(strip_tags($value));
            if (in_array(substr($value, 0, 1), self::$csvInjectionChars)) {
                // Prevent CSV injection for Excel - add space in front if first character is -, @, +, or = (http://georgemauer.net/2017/10/07/csv-injection.html)
                $value = " $value";
            }
            if (strpos($value, static::DEFAULT_ESCAPE_CHAR)!==false) {
                // If value contains " then escape as "" e.g. A quote: "Wow!". -> "A quote: ""Wow!""."
                $returnValue = static::DEFAULT_ESCAPE_CHAR . str_replace(static::DEFAULT_ESCAPE_CHAR, static::DEFAULT_ESCAPE_CHAR.static::DEFAULT_ESCAPE_CHAR, $value) . static::DEFAULT_ESCAPE_CHAR;
            } else if (strpos($value, $delimiter)!==false) {
                // If value contains a comma (and no ") then wrap with "
                $returnValue = static::DEFAULT_ESCAPE_CHAR.$value.static::DEFAULT_ESCAPE_CHAR;
            } else if (strpos($value, PHP_EOL)!==false) {
                // If value contains line breaks (and no " or ,) then wrap with "
                $returnValue = static::DEFAULT_ESCAPE_CHAR.$value.static::DEFAULT_ESCAPE_CHAR;
            } else if(is_numeric($value) && is_float(0+$value)) {
                $returnValue = str_replace('.',$decimalCharacter,"$value");
            } else {
                $returnValue = $value;
            }
        }
        return $returnValue;
    }

    protected function makePkDisplay($record, $outputFormat) {
        global $Proj,$lang;
        $recordDisplay = $record = (string)$record;
        if ($outputFormat=='html') {
            $lowestArm = (array_key_exists($record, $this->record_lowest_arm)) ? $this->record_lowest_arm[$record] : 1;
            $homeLink = "<a class='mr-1' target='_blank' href='".APP_PATH_WEBROOT."DataEntry/record_home.php?pid=$Proj->project_id&id=$record&arm=$lowestArm'>$record</a>";
            $crl = '';
            if (array_key_exists($record, $this->record_labels)) {
                if (count($this->record_labels[$record]) > 1) {
                    foreach ($this->record_labels[$record] as $armNum => $armRecLbl) {
                        $crl .= $lang['global_08']." $armNum: $armRecLbl<br>";
                    }
                    $crl = '<span class="crl">'.trim($crl,'<br>').'</span>';
                } else {
                    $crl = $this->record_labels[$record][$this->record_lowest_arm[$record]];
                }
            }
            $recordDisplay = trim("$homeLink $crl");
        } 
        return $recordDisplay;
    }

    protected function makeEventDisplay($value) { return $value; }
    protected function makeRptFormDisplay($value) { return $value; }
    protected function makeInstanceDisplay($value) { return $value; }

    protected function makeDAGDisplay($value, $outputFormat) { 
        if (trim($value)=='') return '';
        $daglbl = $this->dag_names[$value];
        if ($outputFormat == 'html') {
            switch ($this->report_attr['report_display_data']) {
                case 'RAW': $rtn = $value; break;
                case 'LABEL': //$rtn = $daglbl; break;
                default: $rtn = $daglbl;//.' <span class="text-muted">('.$value.')</span>';
            }
        } else if ($outputFormat=='csvlabels') {
            $rtn = $daglbl;
        } else {
            $rtn = $value;
        }
        return $rtn;
    }

    protected function makeChoiceDisplay($val, $fieldName, $format, $decimalCharacter='', $delimiter='') {
        global $Proj;
        if (!is_array($val) && trim($val)=='') { return ''; }
        $choices = $this->getChoices($fieldName);

        if (
                // combined checkbox: concat all *selected* values/labels into single value
                $Proj->metadata[$fieldName]['element_type']==='checkbox' &&
                $this->report_attr['combine_checkbox_values']
            ) {
            if (!is_null($val) && !is_array($val)) {
                /*$selected=explode(',', $val);
                $val = array();
                foreach ($selected as $s) {
                    $val[$s] = '1';
                }*/ return $val;
            }
            $selVals = array();
            $selLbls = array();
            foreach ($val as $valkey => $cbval) {
                if ($cbval==='1') { // capture selected choices
                    $selVals[] = $valkey;
                    $selLbls[] = $this->module->escape($choices[$valkey]);
                }
            }
            if (count($selVals)==0) {
                $valstr = '';
            } else if ($format=='html') {
                $valstr = ' <span class="text-muted">('.implode(', ',$selVals).')</span>';
            } else {
                $valstr = implode(',',$selVals);
            }
            $lblstr = implode(', ',$selLbls);
            switch ($format){
                case 'html': // return single value: labels and values of selected checkboxes "Choice 1, Choice 3 (1,3)"
                    switch ($this->report_attr['report_display_data']) {
                        case 'LABEL': $outValue = $lblstr; break;
                        case 'RAW': $outValue = $valstr; break;
                        default: $outValue = $lblstr.$valstr; // BOTH
                    }
                    break;
                case 'csv':
                case 'csvraw':
                    $outValue = $valstr; // return single value: comma-separated values of selected choices
                    break;
                case 'csvlabels':
                    $outValue = $lblstr; // return single value: comma-separated labels of selected choices
                    break;
                default:
                    break;
            }
            

        } else if (
                // non-combined checkbox: return array 
                $Proj->metadata[$fieldName]['element_type']==='checkbox' &&
                !$this->report_attr['combine_checkbox_values']
            ) {
            $outValue = array();
            switch ($format){
                case 'html': 
                    $val0 = 'Unchecked (0)'; // TODO translation?
                    $val1 = 'Checked (1)';
                    break;
                case 'csvlabels':
                    $val0 = 'Unchecked'; // TODO translation?
                    $val1 = 'Checked';
                    break;
                case 'csv':
                case 'csvraw':
                default:
                    $val0 = '0';
                    $val1 = '1';
                    break;
            }

            foreach ($val as $valkey => $cbval) {
                switch ($cbval) {
                    case '1': $outValue[$valkey] = $val1; break;
                    case '0': $outValue[$valkey] = $val0; break;
                    default: $outValue[$valkey] = ''; break;
                }
            }
            
        } else {
            // single-select field
            switch ($format) {
                case 'html':
                    $outValue = $this->makeChoiceDisplayHtml($val, $choices);
                    break;
                case 'csvlabels':
                    $outValue = (array_key_exists($val, $choices)) ? $choices[$val] : $val; // key won't exist for concat instances cols or labels export read from file
                    break;
                default:
                    $outValue = $val;
                    break;
            }
        }
        return $outValue; // array for checkboxes
    }

    protected function makeChoiceDisplayHtml($val, $choices) {
        if (is_null($val) || is_array($val) || $val == '') return ''; // can be array when reshaped report has no data for repeating field https://github.com/lsgs/redcap-extended-reports/issues/32
        if (array_key_exists($val, $choices)) {
            $rtn = '';
            switch ($this->report_attr['report_display_data']) {
                case 'LABEL': $rtn .= $this->module->escape($choices[$val]); break;
                case 'RAW': $rtn .= $val; break;
                default: $rtn .= $this->module->escape($choices[$val]).' <span class="text-muted">('.$val.')</span>'; // BOTH
            }
            return $rtn;
        }
        return $val;
    }

    protected function getChoices(string $fieldName): array {
        global $Proj, $missingDataCodes;
        $choices = array();
        if (!isset($Proj->metadata[$fieldName])) { throw new \Exception("$fieldName is not a valid field name"); }
        if ($Proj->metadata[$fieldName]['element_type']==='sql') {
            $choices = \parseEnum(\getSqlFieldEnum($Proj->metadata[$fieldName]['element_enum']));
        } else {
            $choices = \parseEnum($Proj->metadata[$fieldName]['element_enum']);
        }
        if ($this->report_attr['output_missing_data_codes'] && !empty($missingDataCodes)) {
            $choices = $choices + $missingDataCodes; // union not merge to preserve keys
        }
        return $choices;
    }

    protected function makeTextDisplay($val, $fieldName, $valType, $outputFormat, $decimalCharacter) {
        $val = (is_string($val)) ? $val : json_encode($val);
        if (trim($val)=='') { return ''; }
        switch ($valType) {
            case 'date_mdy':
            case 'date_dmy':
                $outVal = ($outputFormat=='html') ? \DateTimeRC::datetimeConvert(substr($val, 0, 10), 'ymd', substr($valType, -3)) : $val; // reformat raw ymd date/datetime value to mdy or dmy, if appropriate
                break;
            case 'datetime_mdy':
            case 'datetime_dmy':
                $outVal = ($outputFormat=='html') ? \DateTimeRC::datetimeConvert(substr($val, 0, 16), 'ymd', substr($valType, -3)) : $val; // reformat raw ymd date/datetime value to mdy or dmy, if appropriate
                break;
            case 'datetime_seconds_mdy':
            case 'datetime_seconds_dmy':
                $outVal = ($outputFormat=='html') ? \DateTimeRC::datetimeConvert($val, 'ymd', substr($valType, -3)) : $val; // reformat raw ymd date/datetime value to mdy or dmy, if appropriate
                break;
            case 'email':
                $outVal = ($outputFormat=='html') ? "<a href='mailto:$val'>$val</a>" : $val;
                break;
            default:
                if (strpos($valType, 'number')===0) {
                    $outVal = str_replace('.',$decimalCharacter,$val);
                } else {
                    $outVal = $val;
                }
                break;
        }
        return \REDCap::filterHtml($outVal);
    }

    protected function makeFileDisplay($val, $fieldName, $format) {
        if ($format==='html' && is_numeric($val)) {
            $redcap_data = method_exists('\REDCap', 'getDataTable') ? \REDCap::getDataTable($this->project_id) : "redcap_data";
            $sql = "select doc_id, stored_name, doc_name, doc_size, record, event_id, instance from redcap_edocs_metadata edm inner join $redcap_data d on edm.project_id=d.project_id and edm.doc_id=d.`value` where edm.project_id=? and field_name=? and doc_id=? and delete_date is null";
            $q = $this->module->query($sql, [$this->project_id, $fieldName, $val]);
            $r = db_fetch_assoc($q);

            $downloadDocUrl = APP_PATH_WEBROOT.'DataEntry/file_download.php?pid='.PROJECT_ID."&s=&record={$r['record']}&event_id={$r['event_id']}&instance={$r['instance']}&field_name=$fieldName&id=$val&doc_id_hash=".\Files::docIdHash($val);
            $fileDlBtn = '<button class="btn btn-defaultrc btn-xs nowrap filedownloadbtn" style="font-size:8pt;" onclick="incrementDownloadCount(\'\',this);window.open(\''.$downloadDocUrl.'\',\'_blank\');"><i class="fas fa-download fs12"></i>  '.$r['doc_name'].'</button>';
            $val = $fileDlBtn;
        }
        return $val;
    }

    protected function makeOntologyDisplay($val, $service, $category, $format) {
        if (trim($val)=='') return '';
        
        $sql = "select label from redcap_web_service_cache where project_id=? and service=? and category=? and `value`=?";
        $q = $this->module->query($sql, [PROJECT_ID, $service, $category, $val]);

        if ($q->num_rows === 0) {
            return \REDCap::filterHtml($val); // no cached label found e.g. because $val is label already
        }
        $r = db_fetch_assoc($q);
        $cachedLabel = $r["label"] ?? '';

        switch ($format){
            case 'html': // return single value: labels and values of selected option
                switch ($this->report_attr['report_display_data']) {
                    case 'LABEL': $outValue = ($cachedLabel==='') ? $val : $cachedLabel; break;
                    case 'RAW': $outValue = $val; break;
                    default: $outValue = $cachedLabel.' <span class="text-muted">('.$val.')</span>'; // BOTH
                }
                break;
            case 'csv':
            case 'csvraw':
                $outValue = $val; // return single value: comma-separated values of selected choices
                break;
            case 'csvlabels':
                $outValue = $cachedLabel; // return single value: comma-separated labels of selected choices
                break;
            default:
                break;
        }
        return \REDCap::filterHtml($outValue);
    }

    protected function truncateLabel($label, $maxlen=100) {
        $maxlen = ($maxlen<21) ? 21 : $maxlen;
        $display_label = \strip_tags(\label_decode($label));
        if (\mb_strlen($display_label) > $maxlen) $display_label = \mb_substr($display_label, 0, $maxlen-20)." ... ".\mb_substr($display_label, -17, 17);
        return $display_label;
    }

    /**
	 * SUMMARY: Get a report in json, xml, csv, or array format. 
     * 
     * Extended Reports: Modified version of REDCap::getReport() that supports superuser access to report data and applies default sort to reshaped reports.
     * 
	 * DESCRIPTION: mixed <b>REDCap::getReport</b> ( int <b>$report_id</b> [, string <b>$outputFormat</b> = 'array' [, bool <b>$exportAsLabels</b> = FALSE [, bool <b>$exportCsvHeadersAsLabels</b> = FALSE ]]] )
	 * DESCRIPTION_TEXT: Given a report id and output format, this method returns a report that has been defined in a project. The default format is Array, but JSON, CSV, and XML are also available.
	 * PARAM: report_id - The id of the report to retrieve. The report_id is found for a given report in the far-right column of a project's "My Reports & Exports" page.
	 * PARAM: outputFormat - The output format of the report's data. Valid options: 'array', 'csv', 'json', and 'xml'. By default, 'array' is used.
	 * PARAM: exportAsLabels - Sets the format of the data returned. If FALSE, it returns the raw data. If TRUE, it returns the data as labels (e.g., "Male" instead of "0"). By default, FALSE is used. This parameter is ignored if return_format = "array" since "array" only returns raw values.
	 * PARAM: exportCsvHeadersAsLabels - Sets the format of the CSV headers returned (only applicable to 'csv' return formats). If FALSE, it returns the variable names as the headers. If TRUE, it returns the fields' Field Label text as the headers. By default, FALSE is used.
	 * RETURN: A report in the requested output format.
	 * VERSION: 8.4.1
	 * EXAMPLE: Simple example to retrieve a report in JSON format.
<pre>
$report = REDCap::getReport('42', 'json');
</pre>
	 * EXAMPLE: Simple example to retrieve a report in CSV format with labels in the data.
<pre>
$report = REDCap::getReport('896', 'csv', true);
</pre>
	 */
	public static function getReport($report_id, $outputFormat='array', $liveFilterLogic='', $liveFilterGroupId='', $liveFilterEventId='', $exportAsLabels=false, $exportCsvHeadersAsLabels=false)
	{
		$report_id = (int)$report_id;
		if (!is_numeric($report_id) || $report_id < 1) return false;
		// Get project_id from report_id
		$project_id = \DataExport::getProjectIdFromReportId($report_id);
		$Proj = new \Project($project_id);
		// Get user rights
		global $user_rights;
/*		$user_rights = array(); LS this section removed because  it breaks super user access to reshaped reports
		if (defined("USERID")) 
		{
			// Get user rights
			$user_rights_proj_user = UserRights::getPrivileges($project_id, USERID);
			$user_rights = $user_rights_proj_user[$project_id][strtolower(USERID)];
			$ur = new \UserRights();
			$user_rights = $ur->setFormLevelPrivileges($user_rights);
			unset($user_rights_proj_user);
		}*/

		// De-Identification settings
        if ((isset($user_rights['forms_export'][$Proj->firstForm]) && $user_rights['forms_export'][$Proj->firstForm] > 1 && $Proj->table_pk_phi) ||
            (isset($_POST['deid-hashid']) && $_POST['deid-hashid']=='on') )
        {
            $hashRecordID = true;
        } else {
            $hashRecordID = false;
        }
		
		$removeIdentifierFields = (isset($_POST['deid-remove-identifiers'])) ? htmlspecialchars($_POST['deid-remove-identifiers'],ENT_QUOTES) : null;
		$removeUnvalidatedTextFields = (isset($_POST['deid-remove-text'])) ? htmlspecialchars($_POST['deid-remove-text'],ENT_QUOTES) : null;
		$removeNotesFields = (isset($_POST['deid-remove-notes'])) ? htmlspecialchars($_POST['deid-remove-notes'],ENT_QUOTES) : null;
		$removeDateFields = (isset($_POST['deid-dates-remove'])) ? htmlspecialchars($_POST['deid-dates-remove'],ENT_QUOTES) : null;
		$dateShiftDates = (isset($_POST['deid-dates-shift'])) ? htmlspecialchars($_POST['deid-dates-shift'],ENT_QUOTES) : false;
		$dateShiftSurveyTimestamps = (isset($_POST['deid-surveytimestamps-shift'])) ? htmlspecialchars($_POST['deid-surveytimestamps-shift'],ENT_QUOTES) : false;

		$outputType = ($outputFormat=='html') ? 'report' : 'export';
		$outputCheckboxLabel = false;
		$outputDags = false;
		$outputSurveyFields = false;
		$selectedInstruments = array();
		$selectedEvents = array();
		$returnIncludeRecordEventArray = false;
		$outputCheckboxLabel = false;
		$includeOdmMetadata = false;
		$storeInFileRepository = false;
		$replaceFileUploadDocId = ($outputFormat!='html');
		//$liveFilterLogic = '';
		//$liveFilterGroupId = '';
		//$liveFilterEventId = '';
		$isDeveloper = true;
        $csvDelimiter=(isset($_POST['csvDelimiter'])) ? htmlspecialchars($_POST['csvDelimiter'],ENT_QUOTES) : ","; 
        $decimalCharacter=(isset($_POST['decimalCharacter'])) ? htmlspecialchars($_POST['decimalCharacter'],ENT_QUOTES) : ''; 
        $returnFieldsForFlatArrayData=array();
        $minimizeAmountDataReturned=false;
        $applyUserDagFilter=true;
        $bypassReportAccessCheck=false;
        $excludeMissingDataCodes=false;
        $returnBlankForGrayFormStatus=(isset($_POST['returnBlankForGrayFormStatus'])) ? htmlspecialchars($_POST['returnBlankForGrayFormStatus'],ENT_QUOTES) : false;
        $doLoggingForExports=true;
        $isDataExportAction=($outputFormat=='html') ? false : true; 
        $project_id_override=null;                           
        $usedForSmartChart=false;
        $returnOnlyFileFields=false;
        $cacheManager=null;
        $cacheOptions=null;

		$reportData = \DataExport::doReport(
			$report_id,
			$outputType,
			'array', // $outputFormat, 
			$exportAsLabels,
			$exportCsvHeadersAsLabels,
			$outputDags,
			$outputSurveyFields,
			$removeIdentifierFields,
			$hashRecordID,
			$removeUnvalidatedTextFields,
			$removeNotesFields,
			$removeDateFields,
			$dateShiftDates,
			$dateShiftSurveyTimestamps,
			$selectedInstruments,
			$selectedEvents,
			$returnIncludeRecordEventArray,
			$outputCheckboxLabel,
			$includeOdmMetadata,
			$storeInFileRepository,
			$replaceFileUploadDocId,
			$liveFilterLogic,
			$liveFilterGroupId,
			$liveFilterEventId,
			$isDeveloper,
            $csvDelimiter,
            $decimalCharacter,
            $returnFieldsForFlatArrayData,
            $minimizeAmountDataReturned,
            $applyUserDagFilter,
            $bypassReportAccessCheck,
            $excludeMissingDataCodes,
            $returnBlankForGrayFormStatus,
            $doLoggingForExports,
            $isDataExportAction,
            $project_id_override,
            $usedForSmartChart,
            $returnOnlyFileFields,
            $cacheManager,
            $cacheOptions
		);

        return self::applyDefaultSorting($report_id, $reportData);
	}

    protected static function applyDefaultSorting($report_id, $reportData) {
        global $Proj;
        $rpt = \DataExport::getReports($report_id);

        // determine sort properties
        $sortFields = $sortTypes = $sortFlags = array();
        for ($i=1; $i<4; $i++) {
            $fld = $rpt["orderby_field$i"];
            if (!is_null($fld)){
                $fldType = $Proj->metadata[$fld]['element_type'];
                $fldValType = $Proj->metadata[$fld]['element_validation_type'];
                $fldIsNum = (
                             ($fld==$Proj->table_pk && $Proj->project['auto_inc_set']=='1') ||
                             $fldType=='calc' || $fldType=='slider' || 
                             contains($fldValType,'number') || $fldValType=='integer' || $fldValType=='int' || $fldValType=='float'
                            );
                $sortFields[$i-1] = $fld;
                $sortTypes[$i-1] = ($rpt["orderby_sort$i"]=='DESC') ? \SORT_DESC : \SORT_ASC;
                $sortFlags[$i-1] = ($fldIsNum) ? \SORT_NUMERIC: \SORT_STRING;
            }
        }

        // make array with data for sorting
        $sortData = array();
        $i = 0;
        foreach ($reportData as $rec => $evtData) {
            foreach ($sortFields as $sortField) {
                $firstValue = static::findFirstNonBlankValueForKey($evtData, "$sortField");
                if ($sortField==$Proj->table_pk && $Proj->project['auto_inc_set']=='1' && contains($firstValue,'-')) {
                    // for dag-autonumbering, convert the dagid-int form into a sortable integer, e.g. 12345-123 -> 123450000000000123
                    list($dagId,$recPart) = explode('-',$firstValue,2);
                    $intMax = \PHP_INT_MAX;
                    $dagPart = str_pad($dagId, strlen("$intMax")-1, '0', \STR_PAD_RIGHT);
                    if (is_numeric($dagPart) && is_numeric($recPart)) {
                        $dagRecSortId = intval($dagPart) + intval($recPart);
                    } else {
                        $dagRecSortId = substr($dagPart,0,-1*strlen($recPart))."$recPart"; // unlikely but could happen if record manually renamed or AutoNumber EM
                    }
                    $sortData[$i][$sortField] = $dagRecSortId;
                } else {
                    $sortData[$i][$sortField] = $firstValue;
                }
            }
            $sortData[$i]['real-record-id'] = $rec;
            $i++;
        }
        
        // Sort the record ids 
        try {
            if (count($sortFields) == 1) {
                $col0 = array_column($sortData, $sortFields[0]);
                array_multisort($col0, $sortTypes[0], $sortFlags[0], $sortData);
            } elseif (count($sortFields) == 2) {
                $col0 = array_column($sortData, $sortFields[0]);
                $col1 = array_column($sortData, $sortFields[1]);
                array_multisort($col0, $sortTypes[0], $sortFlags[0], $col1, $sortTypes[1], $sortFlags[1], $sortData);
            } else {
                $col0 = array_column($sortData, $sortFields[0]);
                $col1 = array_column($sortData, $sortFields[1]);
                $col2 = array_column($sortData, $sortFields[2]);
                array_multisort($col0, $sortTypes[0], $sortFlags[0], $col1, $sortTypes[1], $sortFlags[1], $col2, $sortTypes[2], $sortFlags[2], $sortData);
            }

            // apply sorting to data array
            $sortedReportData = array();
            foreach ($sortData as $sortedRecord) {
                $recId = $sortedRecord['real-record-id'];
                $sortedReportData[$recId] = $reportData[$recId];
                unset($reportData[$recId]);
            }
        } catch (\Throwable $th) {
            return $reportData; // just return unsorted if sorting fails
        }
        
        return $sortedReportData;
    }

    protected static function findFirstNonBlankValueForKey(array $array, string $searchKey): string {
        $firstMatch = '';
        foreach ($array as $key => $value) {
            if (is_array($value)) {
                $firstMatch = static::findFirstNonBlankValueForKey($value, $searchKey);
            } else if ($key==$searchKey) {
                $firstMatch = $value;
            }
            if ($firstMatch!='') {
                break;
            } 
        }
        return "$firstMatch";
    }
}