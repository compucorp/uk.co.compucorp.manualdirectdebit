<?php

use CRM_ManualDirectDebit_Queue_Task_BatchSubmission_PaymentItem as PaymentItem;
use CRM_ManualDirectDebit_Test_Fabricator_Contact as ContactFabricator;

require_once __DIR__ . '/../../../../../BaseHeadlessTest.php';

/**
 * Submitting a payment batch pays its contributions.
 *
 * @group headless
 */
class CRM_ManualDirectDebit_Queue_Task_BatchSubmission_PaymentItemTest extends BaseHeadlessTest {

  private const FEE = 120;

  public function testContributionIsPaidInFull(): void {
    $contributionID = $this->createUnpaidContribution();

    $this->submitBatch($contributionID);

    $this->assertContributionPaid($contributionID);
    $payments = $this->getPayments($contributionID);
    $this->assertCount(1, $payments);
    $this->assertEquals(self::FEE, $payments[0]['total_amount']);
    $this->assertEquals('direct_debit', $payments[0]['payment_instrument_id:name']);
    $this->assertEquals(date('Y-m-d'), substr($payments[0]['trxn_date'], 0, 10));
  }

  /**
   * Part of the instalment can be paid another way before the batch is
   * submitted. The batch pays the rest.
   */
  public function testOnlyOpenBalanceIsPaid(): void {
    $contributionID = $this->createUnpaidContribution();
    civicrm_api3('Payment', 'create', ['contribution_id' => $contributionID, 'total_amount' => 50, 'payment_instrument_id' => 'Cash']);

    $this->submitBatch($contributionID);

    $this->assertContributionPaid($contributionID);
    $this->assertEquals([50, 70], array_column($this->getPayments($contributionID), 'total_amount'));
  }

  /**
   * The contribution was paid another way after it was added to the batch.
   */
  public function testPaidContributionIsNotPaidAgain(): void {
    $contributionID = $this->createUnpaidContribution();
    civicrm_api3('Payment', 'create', ['contribution_id' => $contributionID, 'total_amount' => self::FEE, 'payment_instrument_id' => 'Cash']);

    $this->submitBatch($contributionID);

    $this->assertContributionPaid($contributionID, 'Cash');
    $this->assertCount(1, $this->getPayments($contributionID));
  }

  public function testSubmittingTwicePaysOnce(): void {
    $contributionID = $this->createUnpaidContribution();

    $this->submitBatch($contributionID);
    $this->submitBatch($contributionID);

    $this->assertCount(1, $this->getPayments($contributionID));
  }

  public function testFreeContributionIsCompleted(): void {
    $contributionID = $this->createUnpaidContribution(['total_amount' => 0]);

    $this->submitBatch($contributionID);

    $this->assertContributionPaid($contributionID);
  }

  /**
   * Its amount was lowered after a part payment, for example. It isn't free, so
   * a person has to look at it.
   *
   * @dataProvider getAmountsBelowWhatWasPaid
   */
  public function testContributionWithNothingLeftToPayIsLeftAlone(float $newAmount): void {
    $contributionID = $this->createUnpaidContribution();
    civicrm_api3('Payment', 'create', ['contribution_id' => $contributionID, 'total_amount' => 50, 'payment_instrument_id' => 'Cash']);
    CRM_Core_DAO::executeQuery("UPDATE civicrm_contribution SET total_amount = $newAmount WHERE id = $contributionID");
    CRM_Core_DAO::executeQuery("UPDATE civicrm_line_item SET line_total = $newAmount, unit_price = $newAmount WHERE contribution_id = $contributionID");
    $otherContributionID = $this->createUnpaidContribution();

    $this->submitBatch($contributionID, $otherContributionID);

    $status = \Civi\Api4\Contribution::get(FALSE)->addSelect('contribution_status_id:name')->addWhere('id', '=', $contributionID)->execute()->single();
    $this->assertEquals('Partially paid', $status['contribution_status_id:name']);
    $this->assertEquals([50], array_column($this->getPayments($contributionID), 'total_amount'));
    $this->assertContributionPaid($otherContributionID);
  }

  public function getAmountsBelowWhatWasPaid(): array {
    return [
      'paid in full' => [50],
      'overpaid' => [40],
    ];
  }

  /**
   * The file for the bank has it too, so the money is asked for.
   */
  public function testFailedContributionIsPaid(): void {
    $contributionID = $this->createUnpaidContribution();
    civicrm_api3('Contribution', 'create', ['id' => $contributionID, 'contribution_status_id' => 'Failed']);

    $this->submitBatch($contributionID);

    $this->assertContributionPaid($contributionID);
    $this->assertEquals([self::FEE], array_column($this->getPayments($contributionID), 'total_amount'));
  }

  public function testContributionInTestModeIsPaid(): void {
    $contributionID = $this->createUnpaidContribution(['is_test' => 1]);

    $this->submitBatch($contributionID);

    $this->assertContributionPaid($contributionID);
  }

  /**
   * Batches never sent receipts, also not when the site sends them by default.
   */
  public function testNoReceiptIsSent(): void {
    $contributionID = $this->createUnpaidContribution();
    $mailsBefore = (int) CRM_Core_DAO::singleValueQuery('SELECT COUNT(*) FROM civicrm_mailing_spool');
    Civi::settings()->set('mailing_backend', ['outBound_option' => CRM_Mailing_Config::OUTBOUND_OPTION_REDIRECT_TO_DB]);

    $this->submitBatch($contributionID);

    $this->assertEquals($mailsBefore, (int) CRM_Core_DAO::singleValueQuery('SELECT COUNT(*) FROM civicrm_mailing_spool'));
    $this->assertEmpty(civicrm_api3('Contribution', 'getsingle', ['id' => $contributionID])['receipt_date'] ?? NULL);
  }

  /**
   * One contribution that can't be paid doesn't stop the others.
   */
  public function testOtherContributionsArePaidWhenOneFails(): void {
    $contributionID = $this->createUnpaidContribution();

    $this->submitBatch(999999, $contributionID);

    $this->assertContributionPaid($contributionID);
  }

  /**
   * The payment completes the order, so a membership that waits for it is
   * updated. Setting the contribution to Completed didn't do that.
   */
  public function testPendingMembershipIsActivated(): void {
    $membershipType = CRM_MembershipExtras_Test_Fabricator_MembershipType::fabricate([
      'name' => 'Test Rolling Membership',
      'period_type' => 'rolling',
      'minimum_fee' => self::FEE,
      'duration_interval' => 1,
      'duration_unit' => 'year',
    ]);
    $contributionID = $this->createUnpaidContribution();
    $contactID = civicrm_api3('Contribution', 'getvalue', ['id' => $contributionID, 'return' => 'contact_id']);
    $endDate = date('Y-m-d', strtotime('+1 year -11 days'));
    $membershipID = civicrm_api3('Membership', 'create', [
      'contact_id' => $contactID,
      'membership_type_id' => $membershipType['id'],
      'join_date' => date('Y-m-d', strtotime('-10 days')),
      'start_date' => date('Y-m-d', strtotime('-10 days')),
      'end_date' => $endDate,
      'status_id' => 'Pending',
      'skipStatusCal' => 1,
      'skipLineItem' => 1,
    ])['id'];
    $lineItem = \Civi\Api4\LineItem::get(FALSE)->addWhere('contribution_id', '=', $contributionID)->execute()->first();
    CRM_Core_DAO::executeQuery("UPDATE civicrm_line_item SET entity_table = 'civicrm_membership', entity_id = $membershipID WHERE id = {$lineItem['id']}");
    civicrm_api3('MembershipPayment', 'create', ['membership_id' => $membershipID, 'contribution_id' => $contributionID]);

    $this->submitBatch($contributionID);

    $membership = \Civi\Api4\Membership::get(FALSE)->addSelect('end_date', 'status_id:name')->addWhere('id', '=', $membershipID)->execute()->single();
    $this->assertEquals('New', $membership['status_id:name']);
    $this->assertEquals($endDate, $membership['end_date']);
  }

  private function createUnpaidContribution(array $params = []): int {
    return (int) civicrm_api3('Contribution', 'create', array_merge([
      'contact_id' => ContactFabricator::fabricate()['id'],
      'financial_type_id' => 'Member Dues',
      'total_amount' => self::FEE,
      'receive_date' => date('Y-m-d', strtotime('-5 days')),
      'payment_instrument_id' => 'direct_debit',
      'contribution_status_id' => 'Pending',
      'is_pay_later' => 1,
    ], $params))['id'];
  }

  private function submitBatch(int ...$contributionIDs): void {
    $context = new CRM_Queue_TaskContext();
    $context->log = CRM_Core_Error::createDebugLogger();

    PaymentItem::run($context, array_map(fn($id) => ['contribution_id' => $id, 'mandate_id' => NULL], $contributionIDs));
  }

  private function assertContributionPaid(int $contributionID, string $paymentMethod = 'direct_debit'): void {
    $contribution = \Civi\Api4\Contribution::get(FALSE)
      ->addSelect('contribution_status_id:name', 'payment_instrument_id:name', 'receive_date')
      ->addWhere('id', '=', $contributionID)
      ->addWhere('is_test', 'IN', [TRUE, FALSE])
      ->execute()
      ->single();
    $this->assertEquals('Completed', $contribution['contribution_status_id:name']);
    $this->assertEquals($paymentMethod, $contribution['payment_instrument_id:name']);
    $this->assertEquals(date('Y-m-d', strtotime('-5 days')), substr($contribution['receive_date'], 0, 10), 'The due date stays');
  }

  private function getPayments(int $contributionID): array {
    return (array) \Civi\Api4\FinancialTrxn::get(FALSE)
      ->addSelect('total_amount', 'trxn_date', 'payment_instrument_id:name', 'status_id:name', 'from_financial_account_id:name', 'to_financial_account_id:name')
      ->addJoin('EntityFinancialTrxn AS eft', 'INNER', ['eft.financial_trxn_id', '=', 'id'])
      ->addWhere('eft.entity_table', '=', 'civicrm_contribution')
      ->addWhere('eft.entity_id', '=', $contributionID)
      ->addWhere('is_payment', '=', TRUE)
      ->addOrderBy('id')
      ->execute();
  }

}
