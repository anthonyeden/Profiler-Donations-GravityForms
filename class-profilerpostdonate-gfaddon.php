<?php

if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly

class GFProfilerPostDonate extends GFProfilerCommon {
    protected $_slug = "profiler-postdonation-gf";
    protected $_title = "Profiler / Gravity Forms - Post-Donation Integration Feed";
    protected $_short_title = "Profiler Post-Donation";
    protected $formid;
    protected $form;
    protected $gateways;
    protected static $_instance = null;

    protected $api_type = "json";
    protected $api_domain = "profilersoftware.com";
    protected $apifield_endpoint = "/ProfilerAPI/RapidEndpoint/";
    protected $apifield_apikey = "apiuser";
    protected $apifield_apipass = "apipassword";
    protected $apifield_ipaddress = 'requestIPAddress';
    protected $apifield_formurl = 'pageURL';
    protected $gffield_legacyname = "donation";
    protected $supports_custom_fields = true;
    protected $supports_mailinglists = true;

    public static function get_instance() {
        if (self::$_instance == null) {
            self::$_instance = new GFProfilerPostDonate();
        }

        self::$_instance->form = self::$_instance->get_current_form();
        if(is_array(self::$_instance->form)) {
            self::$_instance->formid = self::$_instance->form["id"];
        }

        return self::$_instance;
    }

    public function init() {
        parent::init();
    }
    
    public function feed_settings_fields_custom() {
        // This function adds all the feed setting fields we need to communicate with Profiler

        $form = $this->get_current_form();
        $feed = $this->get_current_feed();

        $field_settings = self::$_instance->formFields();
        $hiddenFields = self::$_instance->hiddenFields();
        $checkboxRadioFields = self::$_instance->checkboxRadioFields();
        $userdefinedfields = self::$_instance->userDefinedFields();

        // All the fields to add to the feed:
        $fields = array();

        $fields[] = array(
            "label" => 'Comments',
            "type" => "select",
            "name" => "profilerdonation_comments",
            "required" => false,
            "choices" => $field_settings,
        );

        $fields[] = array(
            "label" => 'Extra Comments Text',
            "type" => "textarea",
            "name" => "profilerdonation_commentsextra",
            "required" => false,
            "class" => "merge-tag-support",
            "tooltip" => "This is extra text to be sent to Profiler as an Interaction. Protip: Include Gravity Forms Merge Fields in this textarea to accept user input.",
        );

        $fields[] = array(
            "label" => 'Existing GF Entry ID',
            "type" => "select",
            "name" => "profilerdonation_gfentryid",
            "tooltip" => 'Link it to the Hidden field populated by GF_ENTRY_ID. Entry/form tokens use this entry to look up the Profiler ID; legacy tokens use the supplied Integration ID.',
            "required" => false,
            "choices" => $hiddenFields
        );

        $fields[] = array(
            "label" => 'Existing Profiler Integration ID',
            "type" => "select",
            "name" => "profilerdonation_profilerid",
            "tooltip" => 'Optionally link it to the Hidden field populated by PF_RAPID_ID. Requires the Integration ID/Entry ID security token. Leave unmapped for entry-based lookup.',
            "required" => false,
            "choices" => $hiddenFields
        );

        $fields[] = array(
            "label" => 'User-Submitted Token',
            "type" => "select",
            "name" => "profilerdonation_token",
            "tooltip" => 'Link it to a Hidden field that will hold the existing generated token.',
            "required" => false,
            "choices" => $hiddenFields
        );

        return $fields;
        
    }

    public function process_feed_custom($feed, $entry, $form, $postData, $fromValidatorProcessPFGateway = false) {

        $postData['datatype'] = "OLDON";

        $comments = $this->get_field_value($form, $entry, $feed['meta']['profilerdonation_comments']);

        $comments .= " " . GFCommon::replace_variables($feed['meta']['profilerdonation_commentsextra'], $form, $entry, false, true, false, 'text');
        $comments = html_entity_decode($comments);

        // Only allow ASCII printable characters.
        // This is a work-around to the API endpoint not allowing some characters
        $comments = preg_replace('/[^\x20-\x7E]/','', $comments);

        // Comments
        $postData['comments'] = trim($comments);

        $gfEntryId = $this->get_field_value($form, $entry, $feed['meta']['profilerdonation_gfentryid']);
        $token = $this->get_field_value($form, $entry, $feed['meta']['profilerdonation_token']);

        if(!is_scalar($gfEntryId) || !ctype_digit((string)$gfEntryId) || (int)$gfEntryId <= 0) {
            GFAPI::add_note($entry['id'], 0, '', 'Post-donation Profiler submission skipped: invalid original Gravity Forms Entry ID.', $this->_slug, 'error');
            return false;
        }

        $originalEntry = GFAPI::get_entry($gfEntryId);
        if(!$originalEntry || is_wp_error($originalEntry)) {
            GFAPI::add_note($entry['id'], 0, '', 'Post-donation Profiler submission skipped: original Gravity Forms entry could not be found.', $this->_slug, 'error');
            return false;
        }

        // Prefer entry-based lookup even when a legacy ID field is still mapped.
        $token_required = hash_hmac('sha256', 'hope-donate-postdonate|' . $gfEntryId . '|' . $originalEntry['form_id'], NONCE_SALT);

        $entry_based = is_string($token) && hash_equals($token_required, $token);
        $pfIntegrationId = '';
        $legacy_valid = false;

        if(!$entry_based && is_string($token) && !empty($feed['meta']['profilerdonation_profilerid'])) {
            $pfIntegrationId = $this->get_field_value($form, $entry, $feed['meta']['profilerdonation_profilerid']);

            if(is_scalar($pfIntegrationId) && (string)$pfIntegrationId !== '') {
                $legacy_token = md5(crypt($pfIntegrationId . '/' . $gfEntryId, '$6$rounds=5000$' . md5(NONCE_SALT) . '$'));
                $legacy_valid = hash_equals($legacy_token, $token);
            }
        }

        if(!$entry_based && !$legacy_valid) {
            GFAPI::add_note($entry['id'], 0, '', 'Post-donation Profiler submission skipped: invalid security token.', $this->_slug, 'error');
            return false;
        }

        $originalEntryTime = $originalEntry['date_created'];

        if(strtotime($originalEntryTime) <= time() - 3600) {
            // Don't allow entries older than 1hr
            GFAPI::add_note($entry['id'], 0, '', 'Post-donation Profiler submission skipped: original Gravity Forms entry is more than one hour old.', $this->_slug, 'error');
            return false;
        }

        if($entry_based) {
            $pfIntegrationId = gform_get_meta($gfEntryId, 'profiler_integrationid');
        }

        if(empty($pfIntegrationId)) {
            $note = 'Post-donation Profiler submission skipped: no Profiler integration ID is saved on donation entry #' . $gfEntryId . '. Post-donation entry #' . $entry['id'] . ' was not sent to Profiler.';
            GFAPI::add_note($entry['id'], 0, '', $note, $this->_slug, 'error');
            GFAPI::add_note($gfEntryId, 0, '', $note, $this->_slug, 'error');
            return false;
        }

        // This is the ID of the actual donation entry
        $postData['holdingId'] = $pfIntegrationId;

        return $postData;
    }

    public function process_feed_success($feed, $entry, $form, $pfResponse, $postData) {

        if(isset($pfResponse['dataArray']['success']) && $pfResponse['dataArray']['success'] === true) {
            // Store the Integration ID as meta so we can use it later
            if(isset($pfResponse['dataArray']['integrationId'])) {
                gform_add_meta($entry["id"], "profiler_integrationid_" . $feed['id'], $pfResponse['dataArray']['integrationId'], $form['id']);
                gform_add_meta($entry["id"], "profiler_integration_guid_" . $feed['id'], $pfResponse['dataArray']['integrationGuid'], $form['id']);

                // Used by legacy integrations:
                gform_add_meta($entry["id"], "profiler_integrationid", $pfResponse['dataArray']['integrationId'], $form['id']);
                gform_add_meta($entry["id"], "profiler_integration_guid", $pfResponse['dataArray']['integrationGuid'], $form['id']);
            }
        } else {
            // Profiler failed. Send the failure email.
            $this->sendFailureEmail($entry, $form, $pfResponse, $feed['meta']["profiler".$this->gffield_legacyname."_erroremailaddress"]);
        }
    }

}
