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

use Civi\Test\HeadlessInterface;

/**
 * Derived fields come from the recurring contribution a membership is paid via.
 *
 * Not transactional: the custom fields' schema changes would commit the test transaction.
 *
 * @group headless
 *
 * @covers \CRM_Membership_PaidByLogic
 */
class DerivedFieldsTest extends \PHPUnit\Framework\TestCase implements HeadlessInterface {

  /**
   * @var list<array{string, int}>
   */
  private array $cleanup = [];

  /**
   * @var array<string, mixed>
   */
  private array $previousSettings = [];

  /**
   * @var array<string, string>
   */
  private array $keys = [];

  public function setUpHeadless(): \Civi\Test\CiviEnvBuilder {
    return \Civi\Test::headless()->installMe(__DIR__)->apply();
  }

  protected function setUp(): void {
    parent::setUp();
    $group = $this->create('CustomGroup', [
      'name' => 'derived_fields_test',
      'title' => 'Derived fields test',
      'extends' => 'Membership',
      'style' => 'Inline',
    ]);
    $types = ['paid_via_field' => 'Int', 'payment_frequency_field' => 'Int', 'installment_amount_field' => 'Money'];
    foreach ($types as $setting => $type) {
      $field = $this->create('CustomField', [
        'custom_group_id' => $group,
        'name' => $setting,
        'label' => $setting,
        'data_type' => $type,
        'html_type' => 'Text',
      ]);
      $this->previousSettings[$setting] = CRM_Membership_Settings::getSettings()->getSetting($setting);
      CRM_Membership_Settings::getSettings()->setSetting($setting, $field);
      $this->keys[$setting] = 'custom_' . $field;
    }
  }

  protected function tearDown(): void {
    foreach ($this->previousSettings as $key => $value) {
      CRM_Membership_Settings::getSettings()->setSetting($key, $value);
    }
    foreach (array_reverse($this->cleanup) as [$entity, $id]) {
      civicrm_api4($entity, 'delete', ['checkPermissions' => FALSE, 'where' => [['id', '=', $id]]]);
    }
    parent::tearDown();
  }

  public function testMembershipPaidViaARecurringContributionTakesItsTerms(): void {
    $contact = $this->contact();
    $recur = $this->create('ContributionRecur', [
      'contact_id' => $contact,
      'amount' => '30.00',
      'frequency_unit' => 'month',
      'frequency_interval' => 3,
      'financial_type_id:name' => 'Member Dues',
    ]);

    $membership = $this->membership([
      'contact_id' => $contact,
      $this->keys['paid_via_field'] => $recur,
    ]);

    self::assertSame(['3', '30.00'], $this->terms($membership));
  }

  public function testMembershipWithoutRecurringContributionKeepsItsEnteredTerms(): void {
    $membership = $this->membership([
      'contact_id' => $this->contact(),
      $this->keys['payment_frequency_field'] => 12,
      $this->keys['installment_amount_field'] => '60.00',
    ]);

    civicrm_api3('Membership', 'create', ['id' => $membership, 'source' => 'edited']);
    CRM_Membership_PaidByLogic::getSingleton()->updateDerivedFields();

    self::assertSame(['12', '60.00'], $this->terms($membership));
  }

  /**
   * @return array{string, string}
   *   Payment frequency and installment amount.
   */
  private function terms(int $membershipId): array {
    $keys = [$this->keys['payment_frequency_field'], $this->keys['installment_amount_field']];
    $membership = civicrm_api3('Membership', 'getsingle', ['id' => $membershipId, 'return' => $keys]);
    return [(string) $membership[$keys[0]], (string) $membership[$keys[1]]];
  }

  private function contact(): int {
    return $this->create('Contact', ['contact_type' => 'Individual', 'first_name' => 'Derived', 'last_name' => 'Fields']);
  }

  /**
   * @param array<string, mixed> $values
   */
  private function membership(array $values): int {
    $organization = $this->create('Contact', ['contact_type' => 'Organization', 'organization_name' => 'Derived fields org']);
    $type = $this->create('MembershipType', [
      'name' => 'Derived fields type ' . $organization,
      'member_of_contact_id' => $organization,
      'financial_type_id:name' => 'Member Dues',
      'duration_unit' => 'year',
      'duration_interval' => 1,
      'period_type' => 'rolling',
    ]);
    // APIv3, so the custom_N keys are written as on the membership form.
    $membership = (int) civicrm_api3('Membership', 'create', $values + ['membership_type_id' => $type])['id'];
    $this->cleanup[] = ['Membership', $membership];
    return $membership;
  }

  /**
   * @param array<string, mixed> $values
   */
  private function create(string $entity, array $values): int {
    $id = (int) civicrm_api4($entity, 'create', ['checkPermissions' => FALSE, 'values' => $values])->single()['id'];
    $this->cleanup[] = [$entity, $id];
    return $id;
  }

}
