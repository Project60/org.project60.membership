<?php
/*-------------------------------------------------------+
| Project 60 - Membership Extension                      |
| Copyright (C) 2013-2015 SYSTOPIA                       |
| Author: B. Endres (endres -at- systopia.de)            |
| http://www.systopia.de/                                |
+--------------------------------------------------------+
| This program is released as free software under the    |
| Affero GPL license. You can redistribute it and/or     |
| modify it under the terms of this license which you    |
| can read by viewing the included agpl.txt or online    |
| at www.gnu.org/licenses/agpl.html. Removal of this     |
| copyright header is strictly prohibited without        |
| written permission from the original author(s).        |
+--------------------------------------------------------*/
declare(strict_types = 1);

use Civi\Api4\MembershipStatus;
use Civi\Core\SettingsMetadata;
use CRM_Membership_ExtensionUtil as E;

/**
 * Settings logic for membership extension
 */
class CRM_Membership_Settings {

  public const CUSTOM_MEMBERSHIP_TOKEN_COUNT = 5;

  public const SETTING_PREFIX = 'p60_membership_';

  public const LEGACY_SETTING = 'p60_membership_settings';

  public const KEYS = [
    'sync_mapping',
    'sync_range',
    'grace_period',
    'live_statuses',
    'sync_minimum_date',
    'sync_maximum_date',
    'membership_number_field',
    'membership_number_generator',
    'membership_number_show',
    'hide_auto_renewal',
    'paid_via_field',
    'record_fee_updates',
    'update_membership_status',
    'paid_by_field',
    'annual_amount_field',
    'installment_amount_field',
    'diff_amount_field',
    'payment_frequency_field',
    'payment_type_field',
    'payment_type_field_mapping',
    'membership_cancellation_date_field',
    'membership_cancellation_reason_field',
    'missing_period_amount_field',
    'paid_via_end_with_status',
    'custom_token_1',
    'custom_token_2',
    'custom_token_3',
    'custom_token_4',
    'custom_token_5',
  ];

  /**
   * singleton object */
  protected static $singleton = NULL;

  /**
   * cached data on the paid_via field */
  protected $paid_via_field = NULL;
  protected $paid_by_field = NULL;
  protected $field_cache = NULL;

  /**
   * CRM_Membership_Settings constructor.
   */
  protected function __construct() {
  }

  /**
   * Get the settings singleton object
   * @return CRM_Membership_Settings
   */
  public static function getSettings() {
    if (self::$singleton === NULL) {
      self::$singleton = new CRM_Membership_Settings();
    }
    return self::$singleton;
  }

  /**
   * Set a named setting to the given value
   * @param string $key name
   * @throws \CRM_Core_Exception
   */
  public function setSetting(string $key, mixed $value): void {
    if (!in_array($key, self::KEYS, TRUE)) {
      throw new CRM_Core_Exception(sprintf('Unknown membership setting "%s".', $key));
    }
    Civi::settings()->set(self::SETTING_PREFIX . $key, $value);
  }

  /**
   * Get a named setting
   * @param string $key
   * @return mixed|null
   */
  public function getSetting(string $key): mixed {
    if (!in_array($key, self::KEYS, TRUE)) {
      return NULL;
    }

    return Civi::settings()->get(self::SETTING_PREFIX . $key);
  }

  /**
   * Get a date expression based on strtotime() parsing
   *
   * @param $key string settings key
   * @param $warn boolean is set, an invalid string will cause a warning
   * @return string|null setting as ISO time string (if set and valid)
   */
  public function getStrtotimeDate($key, $warn = FALSE) {
    $value = $this->getSetting($key);
    if ($value === NULL || $value === '' || $value === '0') {
      return NULL;
    }

    // there is a setting -> parse
    $parsed_time = strtotime($value);
    if ($parsed_time) {
      return date('Y-m-d H:i:s', $parsed_time);
    }
    else {
      // this could not be parsed
      if ($warn) {
        CRM_Core_Session::setStatus(E::ts("The value '%1' is invalid and will be ignored.", [1 => $value]),
          E::ts('Invalid expression'), 'warn');
      }
      return NULL;
    }
  }

  /**
   * Get the field ID of the selected paid_by field
   * @return int|null
   */
  public function getPaidByFieldID(): ?int {
    return $this->getFieldIdSetting('paid_by_field');
  }

  /**
   * Get the field data of the paid_by field
   * or NULL if none set;
   */
  public function getPaidByField() {
    $field_id = $this->getPaidByFieldID();
    return $this->getFieldInfo($field_id);
  }

  /**
   * Get the field ID of the selected paid_by field
   * @return int|null
   */
  public function getMissingAmountFieldID(): ?int {
    return $this->getFieldIdSetting('missing_period_amount_field');
  }

  /**
   * Get the field data of the missing
   *   amount for an extension
   */
  public function getMissingAmountField() {
    $field_id = $this->getMissingAmountFieldID();
    return $this->getFieldInfo($field_id);
  }

  /**
   * Get the field ID of the selected paid_via field
   * @return int|null
   */
  public function getPaidViaFieldID(): ?int {
    return $this->getFieldIdSetting('paid_via_field');
  }

  /**
   * Get the field data of the paid_via field
   * or NULL if none set;
   */
  public function getPaidViaField() {
    $field_id = $this->getPaidViaFieldID();
    return $this->getFieldInfo($field_id);
  }

  /**
   * Put the requested field IDs in the cache
   *
   * @param $ids
   */
  public function cacheFields($field_ids) {
    $fields_to_load = [];
    foreach ($field_ids as $field_id) {
      if (!isset($this->field_cache[$field_id])) {
        $fields_to_load[] = $field_id;
      }
    }

    if ($fields_to_load !== []) {
      $field_infos = civicrm_api3('CustomField', 'get', [
        'id'         => ['IN' => $fields_to_load],
        'sequential' => 0,
        'return'     => 'column_name,id,label,custom_group_id',
      ]);

      $groups_to_load = [];
      foreach ($field_infos['values'] as $field_info) {
        $groups_to_load[] = $field_info['custom_group_id'];
      }

      $group_data = civicrm_api3('CustomGroup', 'get', [
        'id'         => ['IN' => $groups_to_load],
        'sequential' => 0,
        'return'     => 'id,table_name',
      ]);

      // finally: fill the cache
      foreach ($fields_to_load as $field_id) {
        if (isset($field_infos['values'][$field_id])) {
          $field = $field_infos['values'][$field_id];
          $field['key'] = 'custom_' . $field_id;
          $field['table_name'] = $group_data['values'][$field['custom_group_id']]['table_name'];

          $this->field_cache[$field_id] = $field;

        }
        else {
          $this->field_cache[$field_id] = 'MISSING';
        }
      }
    }
  }

  /**
   * Get an info block for the given field ID
   */
  public function getFieldInfo($field_id) {
    if ($field_id) {
      if (!isset($this->field_cache[$field_id])) {
        // load the field data
        $field_info = civicrm_api3('CustomField', 'getsingle', [
          'id'     => $field_id,
          'return' => 'column_name,id,label,custom_group_id,option_group_id',
        ]);
        $field_info['key'] = 'custom_' . $field_id;

        // add some of the group data as well
        $group_data = civicrm_api3('CustomGroup', 'getsingle', [
          'id'     => $field_info['custom_group_id'],
          'return' => 'id,table_name',
        ]);
        $field_info['table_name'] = $group_data['table_name'];
        $this->field_cache[$field_id] = $field_info;
      }
      return $this->field_cache[$field_id];
    }
    return NULL;
  }

  /**
   * Get the derived fields from the settings
   *
   * @return array with the settings names mapped to the custom field objects
   */
  public function getDerivedFields() {
    $field_keys = ['paid_via_field', 'annual_amount_field', 'installment_amount_field', 'diff_amount_field',
      'payment_frequency_field', 'payment_type_field',
    ];
    return $this->getFields($field_keys);
  }

  /**
   * Get the fields from the settings (if enabled)
   *
   * @param $field_keys array of field keys in settings
   * @return array with the settings names mapped to the custom field objects
   */
  public function getFields($field_keys) {
    $settings = CRM_Membership_Settings::getSettings();
    $active_field_ids = [];
    foreach ($field_keys as $field_key) {
      $field_id = $settings->getSetting($field_key);
      if ((int) $field_id !== 0) {
        $active_field_ids[] = $field_id;
      }
    }

    $settings->cacheFields($active_field_ids);

    $active_fields = [];
    foreach ($field_keys as $field_key) {
      $field_id = $settings->getSetting($field_key);
      if ((int) $field_id !== 0) {
        $field = $settings->getFieldInfo($field_id);
        if ($field !== NULL) {
          $active_fields[$field_key] = $field;
        }
      }
    }

    return $active_fields;
  }

  /**
   * get the syncmap property
   * default is the mapping that is defined by the membership_types' financial type id
   *
   * @return array<int, list<int>>
   */
  public function getSyncMapping(): array {
    $mapping = $this->getSetting('sync_mapping');
    if (!is_array($mapping) || $mapping === []) {
      $mapping = CRM_Membership_Settings::_getDefaultSyncmap();
    }

    $normalised = [];
    foreach ($mapping as $financial_type_id => $membership_type_ids) {
      if (is_string($membership_type_ids)) {
        $membership_type_ids = $membership_type_ids === '' ? [] : explode(',', $membership_type_ids);
      }
      elseif (!is_array($membership_type_ids)) {
        $membership_type_ids = is_scalar($membership_type_ids) ? [$membership_type_ids] : [];
      }

      $ids = [];
      foreach ($membership_type_ids as $membership_type_id) {
        if (is_scalar($membership_type_id) && (int) $membership_type_id !== 0) {
          $ids[] = (int) $membership_type_id;
        }
      }
      $normalised[(int) $financial_type_id] = $ids;
    }

    return $normalised;
  }

  /**
   * get the sync range property (number of days)
   * which describes how far back the membership<->payment mapping should be performed
   *
   * default is 400 (days)
   * @return int
   */
  public function getSyncRange() {
    return (int) $this->getSetting('sync_range');
  }

  /**
   * Get the IDs of the 'live' statuses, i.e. the ones that can be assigned payments
   *  Default is the active statuses counting as current membership (new, current, grace)
   *
   * @return array
   */
  public function getLiveStatusIDs() {
    $status_ids = $this->getSetting('live_statuses');
    if (!is_array($status_ids) || $status_ids === []) {
      return MembershipStatus::get(FALSE)
        ->addSelect('id')
        ->addWhere('is_current_member', '=', TRUE)
        ->addWhere('is_active', '=', TRUE)
        ->execute()
        ->column('id');
    }
    else {
      return $status_ids;
    }
  }

  /**
   * get the sync range property (number of days)
   * which describes how far back the membership<->payment mapping should be performed
   *
   * default is 32 (days)
   * @return int
   */
  public function getSyncGracePeriod() {
    // TODO: updater: synce_graceperiod
    return (int) $this->getSetting('grace_period');
  }

  /**
   * extracts the default syncmapString from the membership types
   */
  protected static function _getDefaultSyncmap() {
    $mapping = [];
    $membership_types = civicrm_api3('MembershipType', 'get',
       ['is_active' => 1, 'option.limit' => 9999]);
    if ((int) $membership_types['is_error'] === 0) {
      foreach ($membership_types['values'] as $membership_type) {
        $key = $membership_type['id'];
        $value = $membership_type['financial_type_id'];
        if ((int) $key !== 0 && (int) $value !== 0) {
          if (isset($mapping[$key])) {
            $mapping[$key][] = $value;
          }
          else {
            $mapping[$key] = [$value];
          }
        }
      }
    }
    else {
      error_log('org.project60.membership: Cannot read membership types - ' . $membership_types['error_message']);
    }
    return $mapping;
  }

  /**
   * Get the last membership ID as processed by the Membership.process API command when used with the 'limit' parameter
   *
   * @return int membership ID
   */
  public function getLastProcessedMembershipID() {
    return (int) Civi::settings()->get('p60_membership_last_processed_id');
  }

  /**
   * Set the last membership ID processed by the Membership.process API command when used with the 'limit' parameter
   *
   * @param $id int membership ID
   */
  public function setLastProcessedMembershipID($id) {
    Civi::settings()->set('p60_membership_last_processed_id', (int) $id);
  }

  public static function migrateLegacySettings(): void {
    /** @var \Civi\Core\SettingsManager $manager */
    $manager = Civi::service('settings_manager');
    $manager->flush();

    $settings = Civi::settings();
    $legacy = $settings->get(self::LEGACY_SETTING);
    if (is_array($legacy)) {
      /** @var array<string, array{type?: string}> $metadata */
      $metadata = SettingsMetadata::getMetadata();
      foreach (self::KEYS as $key) {
        $name = self::SETTING_PREFIX . $key;
        if (!array_key_exists($key, $legacy) || $settings->hasExplicit($name)) {
          continue;
        }
        $value = self::normaliseLegacyValue($legacy[$key], $metadata[$name]['type'] ?? 'String');
        if ($value !== NULL) {
          $settings->set($name, $value);
        }
      }
    }

    if ($settings->hasExplicit(self::LEGACY_SETTING)) {
      $settings->revert(self::LEGACY_SETTING);
    }
    self::$singleton = NULL;
  }

  private static function normaliseLegacyValue(mixed $value, string $type): mixed {
    if ($value === NULL || $value === '' || $value === []) {
      return NULL;
    }

    return match ($type) {
      'Integer' => is_numeric($value) && (int) $value !== 0 ? (int) $value : NULL,
      'Boolean' => (bool) $value ? TRUE : NULL,
      'Array' => is_array($value) ? $value : NULL,
      default => is_scalar($value) ? (string) $value : NULL,
    };
  }

  private function getFieldIdSetting(string $key): ?int {
    $value = $this->getSetting($key);

    return is_numeric($value) && (int) $value !== 0 ? (int) $value : NULL;
  }

}
