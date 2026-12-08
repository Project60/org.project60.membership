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

use Civi\Core\HookInterface;
use Civi\Test\HeadlessInterface;

/**
 * Fee changes written without a logged-in contact (cron, cv, queue workers).
 *
 * Not transactional: the test transaction would absorb the rollback-only mark
 * that a failing fee change activity leaves on the membership's transaction.
 *
 * @group headless
 *
 * @covers \CRM_Membership_FeeChangeLogic
 */
class FeeChangeWithoutSessionTest extends \PHPUnit\Framework\TestCase implements HeadlessInterface, HookInterface {

  /**
   * @var list<array{string, int}>
   */
  private array $cleanup = [];

  private bool $failActivities = FALSE;

  /**
   * @var array<string, mixed>
   */
  private array $previousSettings = [];

  public function setUpHeadless(): \Civi\Test\CiviEnvBuilder {
    return \Civi\Test::headless()->installMe(__DIR__)->apply();
  }

  protected function tearDown(): void {
    $this->failActivities = FALSE;
    foreach ($this->previousSettings as $key => $value) {
      CRM_Membership_Settings::getSettings()->setSetting($key, $value);
    }
    foreach (array_reverse($this->cleanup) as [$entity, $id]) {
      civicrm_api4($entity, 'delete', ['checkPermissions' => FALSE, 'where' => [['id', '=', $id]]]);
    }
    CRM_Core_Session::singleton()->set('userID', NULL);
    parent::tearDown();
  }

  public function hook_civicrm_pre(string $op, string $objectName, mixed $id, mixed &$params): void {
    if ($this->failActivities && $objectName === 'Activity') {
      throw new \CRM_Core_Exception('Activity refused by the test');
    }
  }

  public function testFeeChangeWithoutSessionIsStoredAndRecorded(): void {
    [$membershipId, $contactId] = $this->createMembershipWithoutSession();

    $this->setAnnualAmount($membershipId, 250);

    self::assertEquals(250, $this->getAnnualAmount($membershipId));
    $activity = \Civi\Api4\Activity::get(FALSE)
      ->addWhere('activity_type_id', '=', CRM_Membership_FeeChangeLogic::getSingleton()->getActivityTypeID())
      ->addWhere('source_record_id', '=', $membershipId)
      ->addSelect('source_contact_id')
      ->execute()
      ->single();
    self::assertSame($contactId, $activity['source_contact_id']);
  }

  public function testFeeChangeIsStoredWhenTheActivityFails(): void {
    [$membershipId] = $this->createMembershipWithoutSession();
    $this->failActivities = TRUE;

    $this->setAnnualAmount($membershipId, 250);

    self::assertEquals(250, $this->getAnnualAmount($membershipId));
  }

  /**
   * @return array{int, int} membership ID and its contact ID
   */
  private function createMembershipWithoutSession(): array {
    $group = $this->create('CustomGroup', [
      'name' => 'fee_session_test',
      'title' => 'Fee session test',
      'extends' => 'Membership',
      'style' => 'Inline',
    ]);
    $field = $this->create('CustomField', [
      'custom_group_id' => $group,
      'name' => 'annual',
      'label' => 'Annual',
      'data_type' => 'Money',
      'html_type' => 'Text',
    ]);
    $settings = CRM_Membership_Settings::getSettings();
    foreach (['annual_amount_field' => $field, 'record_fee_updates' => '1'] as $key => $value) {
      $this->previousSettings[$key] = $settings->getSetting($key);
      $settings->setSetting($key, $value);
    }
    // Exists on a live site; created inside the write, its DDL would commit the transaction.
    CRM_Membership_FeeChangeLogic::getSingleton()->getActivityTypeID();

    $org = $this->create('Contact', ['contact_type' => 'Organization', 'organization_name' => 'Fee session org']);
    $contact = $this->create('Contact', [
      'contact_type' => 'Individual',
      'first_name' => 'Fee',
      'last_name' => 'Session',
    ]);
    $type = $this->create('MembershipType', [
      'name' => 'Fee session type',
      'member_of_contact_id' => $org,
      'financial_type_id:name' => 'Member Dues',
      'duration_unit' => 'year',
      'duration_interval' => 1,
      'period_type' => 'rolling',
    ]);
    $membership = $this->create('Membership', ['contact_id' => $contact, 'membership_type_id' => $type]);

    // A later request: fee changes of memberships created in this process are not recorded.
    $singleton = new \ReflectionProperty(CRM_Membership_FeeChangeLogic::class, 'singleton');
    $singleton->setValue(NULL, NULL);
    CRM_Core_Session::singleton()->set('userID', NULL);
    self::assertNull(CRM_Core_Session::getLoggedInContactID());

    return [$membership, $contact];
  }

  private function setAnnualAmount(int $membershipId, int $amount): void {
    \Civi\Api4\Membership::update(FALSE)
      ->addWhere('id', '=', $membershipId)
      ->addValue('fee_session_test.annual', $amount)
      ->execute();
  }

  private function getAnnualAmount(int $membershipId): mixed {
    return \Civi\Api4\Membership::get(FALSE)
      ->addWhere('id', '=', $membershipId)
      ->addSelect('fee_session_test.annual')
      ->execute()
      ->single()['fee_session_test.annual'];
  }

  /**
   * @param array<string, mixed> $values
   *
   * @return int ID of the created record
   */
  private function create(string $entity, array $values): int {
    $id = civicrm_api4($entity, 'create', ['checkPermissions' => FALSE, 'values' => $values])->single()['id'];
    self::assertIsInt($id);
    $this->cleanup[] = [$entity, $id];
    return $id;
  }

}
