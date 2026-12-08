<?php
/*-------------------------------------------------------+
| Project 60 - Membership Extension                      |
| Copyright (C) 2026 SYSTOPIA                            |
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

use Civi\Api4\ContributionRecur;
use Civi\Api4\CustomField;
use Civi\Test\CiviEnvBuilder;

/**
 * Ending a membership ends the SEPA mandate paying for it.
 *
 * Needs CiviSEPA (org.project60.sepa) in the extension directory.
 *
 * @group headless
 *
 * @covers \CRM_Membership_PaidByLogic
 */
class PaidViaEndContractTest extends CRM_Membership_TestBase {

  private const SEPA = 'org.project60.sepa';

  /**
   * @var array<string, mixed>
   */
  private array $previousSettings = [];

  public function setUpHeadless(): CiviEnvBuilder {
    $builder = \Civi\Test::headless();
    if (self::sepaAvailable()) {
      $builder->install(self::SEPA);
    }
    return $builder->installMe(__DIR__)->apply();
  }

  public function setUp(): void {
    if (!function_exists('sepa_civicrm_install')) {
      self::markTestSkipped('Needs CiviSEPA (' . self::SEPA . ') in the extension directory.');
    }
    parent::setUp();
  }

  public function tearDown(): void {
    foreach ($this->previousSettings as $key => $value) {
      CRM_Membership_Settings::getSettings()->setSetting($key, $value);
    }
    parent::tearDown();
  }

  public function testEndingTheMembershipTerminatesItsMandate(): void {
    $contactId = (int) $this->createRandomContact();
    $memberDues = CRM_Core_PseudoConstant::getKey(
      'CRM_Contribute_BAO_Contribution', 'financial_type_id', 'Member Dues'
    );
    $mandate = civicrm_api3('SepaMandate', 'createfull', [
      'contact_id' => $contactId,
      'type' => 'RCUR',
      'iban' => 'DE02120300000000202051',
      'amount' => '10.00',
      'frequency_unit' => 'month',
      'frequency_interval' => 1,
      'cycle_day' => 1,
      'start_date' => date('Y-m-d'),
      'financial_type_id' => $memberDues,
      'creditor_id' => $this->createCreditor(),
    ]);
    self::assertIsArray($mandate);
    $recurId = (int) $mandate['values'][$mandate['id']]['entity_id'];
    $cancelled = (int) CRM_Core_PseudoConstant::getKey('CRM_Member_BAO_Membership', 'status_id', 'Cancelled');
    $this->setSetting('paid_via_field', $this->getPaidViaFieldId());
    $this->setSetting('paid_via_end_with_status', [$cancelled]);
    $paidViaKey = CRM_Membership_Settings::getSettings()->getPaidViaField()['key'];
    $membership = $this->createMembership(['contact_id' => $contactId, $paidViaKey => $recurId]);

    civicrm_api3('Membership', 'create', [
      'id' => $membership['id'],
      'status_id' => $cancelled,
      'is_override' => 1,
    ]);

    $endDate = ContributionRecur::get(FALSE)->addWhere('id', '=', $recurId)->execute()->single()['end_date'];
    self::assertSame(date('Y-m-d'), substr((string) $endDate, 0, 10));
  }

  private static function sepaAvailable(): bool {
    return in_array(self::SEPA, CRM_Extension_System::singleton()->getFullContainer()->getKeys(), TRUE);
  }

  private function setSetting(string $key, mixed $value): void {
    $settings = CRM_Membership_Settings::getSettings();
    if (!array_key_exists($key, $this->previousSettings)) {
      $this->previousSettings[$key] = $settings->getSetting($key);
    }
    $settings->setSetting($key, $value);
  }

  private function createCreditor(): int {
    $creditor = civicrm_api3('SepaCreditor', 'create', [
      'creditor_id' => $this->createRandomContact(),
      'identifier' => 'DE98ZZZ09999999999',
      'name' => 'Test Creditor',
      'label' => 'Test Creditor',
      'address' => 'Teststr. 1, 10115 Berlin',
      'iban' => 'DE89370400440532013000',
      'bic' => 'COBADEFFXXX',
      'mandate_prefix' => 'TEST',
      'currency' => 'EUR',
      'creditor_type' => 'SEPA',
      'mandate_active' => 1,
    ]);
    self::assertIsArray($creditor);
    return (int) $creditor['id'];
  }

  private function getPaidViaFieldId(): int {
    return (int) CustomField::create(FALSE)
      ->addValue('custom_group_id', $this->getMembershipCustomGroupID())
      ->addValue('name', 'test_paid_via_field')
      ->addValue('label', 'Paid via')
      ->addValue('data_type', 'Int')
      ->addValue('html_type', 'Text')
      ->execute()
      ->single()['id'];
  }

}
