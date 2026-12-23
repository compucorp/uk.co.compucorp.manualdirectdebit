<?php

use CRM_ManualDirectDebit_Batch_BatchHandler as BatchHandler;
use CRM_ManualDirectDebit_Common_MandateStorageManager as MandateStorageManager;
use CRM_ManualDirectDebit_Test_Fabricator_Contact as ContactFabricator;
use CRM_ManualDirectDebit_Test_Fabricator_Mandate as MandateFabricator;
use CRM_ManualDirectDebit_Test_Fabricator_RecurringContribution as RecurringContributionFabricator;

require_once __DIR__ . '/../../../../BaseHeadlessTest.php';

/**
 * What Manual Direct Debit answers when staff cancel a recurring contribution.
 *
 * @group headless
 */
class CRM_ManualDirectDebit_Hook_MembershipExtras_RecurContributionCancellationTest extends BaseHeadlessTest {

  /**
   * @var int
   */
  private $contactID;

  /**
   * @var string
   */
  private $originatorNumber;

  public function setUp(): void {
    $this->contactID = (int) ContactFabricator::fabricate()['id'];
    $this->originatorNumber = CRM_ManualDirectDebit_Test_Fabricator_OriginatorNumber::fabricate()['values'][0]['value'];
  }

  public function testRecurringContributionWithoutAMandateIsNotAnswered(): void {
    $recurID = $this->createRecurringContribution();

    $usage = $this->getEmptyUsage();
    manualdirectdebit_membershipextras_recurContributionMandateUsage(['id' => $recurID], $usage);
    $isProcessed = NULL;
    manualdirectdebit_membershipextras_preRecurContributionCancellation(['id' => $recurID, 'is_mandate_shared' => FALSE], TRUE, $isProcessed);

    $this->assertSame($this->getEmptyUsage(), $usage);
    $this->assertNull($isProcessed);
  }

  public function testEverythingOnTheMandateIsListed(): void {
    $mandateID = $this->createMandate();
    $planID = $this->createRecurringContribution($mandateID);
    $otherPlanID = $this->createRecurringContribution($mandateID);
    $this->createRecurringContribution($this->createMandate());

    $usage = $this->getEmptyUsage();
    manualdirectdebit_membershipextras_recurContributionMandateUsage(['id' => $planID], $usage);

    $this->assertSame('manual_direct_debit', $usage['provider']);
    $this->assertTrue($usage['has_mandate']);
    $this->assertFalse($usage['has_subscription']);
    $this->assertEqualsCanonicalizing([$planID, $otherPlanID], $usage['used_by']);
  }

  /**
   * It keeps the link to its old mandate. An answer here would hide that the
   * provider could not cancel it.
   */
  public function testPlanThatMovedToAPaymentProviderIsNotAnswered(): void {
    $mandateID = $this->createMandate();
    $planID = $this->createRecurringContribution($mandateID);
    $this->moveToPaymentProvider($planID);

    $usage = $this->getEmptyUsage();
    manualdirectdebit_membershipextras_recurContributionMandateUsage(['id' => $planID], $usage);
    $isProcessed = FALSE;
    manualdirectdebit_membershipextras_preRecurContributionCancellation(['id' => $planID, 'is_mandate_shared' => FALSE], TRUE, $isProcessed);

    $this->assertSame($this->getEmptyUsage(), $usage);
    $this->assertFalse($isProcessed);
    $this->assertSame('recurring_contribution', $this->getMandateCodeName($mandateID));
  }

  public function testPlanThatMovedToAPaymentProviderNoLongerUsesTheMandate(): void {
    $mandateID = $this->createMandate();
    $planID = $this->createRecurringContribution($mandateID);
    $this->moveToPaymentProvider($this->createRecurringContribution($mandateID));

    $usage = $this->getEmptyUsage();
    manualdirectdebit_membershipextras_recurContributionMandateUsage(['id' => $planID], $usage);

    $this->assertSame([$planID], $usage['used_by']);
  }

  public function testInstalmentsInAPaymentsBatchAreListed(): void {
    $mandateID = $this->createMandate();
    $oldPlanID = $this->createRecurringContribution($mandateID);
    $planID = $this->createRecurringContribution($mandateID);
    $otherPlanID = $this->createRecurringContribution($mandateID);
    $paymentsBatchID = $this->createBatch(BatchHandler::BATCH_TYPE_PAYMENTS);
    $instructionsBatchID = $this->createBatch(BatchHandler::BATCH_TYPE_INSTRUCTIONS);
    $discardedBatchID = $this->createBatch(BatchHandler::BATCH_TYPE_PAYMENTS);
    civicrm_api3('Batch', 'create', ['id' => $discardedBatchID, 'status_id' => 'Discarded']);

    $inBatchOld = $this->createContribution($oldPlanID, 'Pending', $paymentsBatchID);
    $inBatch = $this->createContribution($planID, 'Pending', $paymentsBatchID);
    $partlyPaidInBatch = $this->createContribution($planID, 'Partially paid', $paymentsBatchID);
    $this->createContribution($planID, 'Pending', NULL);
    $this->createContribution($planID, 'Pending', $instructionsBatchID);
    $this->createContribution($planID, 'Pending', $discardedBatchID);
    $this->createContribution($planID, 'Completed', $paymentsBatchID);
    $this->createContribution($otherPlanID, 'Pending', $paymentsBatchID);

    $usage = $this->getEmptyUsage();
    manualdirectdebit_membershipextras_recurContributionMandateUsage(['id' => $planID, 'also_cancelling' => [$oldPlanID]], $usage);

    $this->assertSame([
      $oldPlanID => [$inBatchOld],
      $planID => [$inBatch, $partlyPaidInBatch],
    ], $usage['submitted']);
  }

  public function testMandateThatNothingElseUsesIsSetTo0C(): void {
    $mandateID = $this->createMandate();
    $planID = $this->createRecurringContribution($mandateID);

    $isProcessed = NULL;
    manualdirectdebit_membershipextras_preRecurContributionCancellation(['id' => $planID, 'is_mandate_shared' => FALSE], TRUE, $isProcessed);

    $this->assertTrue($isProcessed);
    $this->assertSame(MandateStorageManager::DD_CODE_NAME_CANCELDIRECTDEBIT, $this->getMandateCodeName($mandateID));
  }

  /**
   * Its plan was cancelled while the mandate, or an instalment, was still in an
   * open batch.
   *
   * @dataProvider provideBatchTasks
   */
  public function testSubmittingABatchKeeps0C(string $task, string $codeOfAnActiveMandate): void {
    $cancelledMandateID = $this->createMandate(MandateStorageManager::DD_CODE_NAME_CANCELDIRECTDEBIT);
    $activeMandateID = $this->createMandate('new_direct_debit_i_setup');
    $context = new CRM_Queue_TaskContext();
    $context->log = CRM_Core_Error::createDebugLogger();

    $task::run($context, array_map(fn($mandateID) => ['mandate_id' => $mandateID, 'contribution_id' => 0], [$cancelledMandateID, $activeMandateID]));

    $this->assertSame(MandateStorageManager::DD_CODE_NAME_CANCELDIRECTDEBIT, $this->getMandateCodeName($cancelledMandateID));
    $this->assertSame($codeOfAnActiveMandate, $this->getMandateCodeName($activeMandateID));
  }

  public function provideBatchTasks(): array {
    return [
      'instructions' => [CRM_ManualDirectDebit_Queue_Task_BatchSubmission_InstructionItem::class, 'first_time_payment'],
      'payments' => [CRM_ManualDirectDebit_Queue_Task_BatchSubmission_PaymentItem::class, 'recurring_contribution'],
    ];
  }

  /**
   * The rule is the same whatever the code was, for example a mandate that
   * was never sent to the bank.
   */
  public function testMandateThatWasNeverSentIsSetTo0CToo(): void {
    $mandateID = $this->createMandate('new_direct_debit_i_setup');
    $planID = $this->createRecurringContribution($mandateID);

    $isProcessed = NULL;
    manualdirectdebit_membershipextras_preRecurContributionCancellation(['id' => $planID, 'is_mandate_shared' => FALSE], TRUE, $isProcessed);

    $this->assertSame(MandateStorageManager::DD_CODE_NAME_CANCELDIRECTDEBIT, $this->getMandateCodeName($mandateID));
  }

  public function testSharedMandateIsNotChanged(): void {
    $mandateID = $this->createMandate();
    $planID = $this->createRecurringContribution($mandateID);
    $this->createRecurringContribution($mandateID);

    $isProcessed = NULL;
    manualdirectdebit_membershipextras_preRecurContributionCancellation(['id' => $planID, 'is_mandate_shared' => TRUE], TRUE, $isProcessed);

    $this->assertTrue($isProcessed);
    $this->assertSame('recurring_contribution', $this->getMandateCodeName($mandateID));
  }

  /**
   * An older Membership Extras doesn't say whether the mandate is shared.
   */
  public function testNothingChangesWhenNotToldWhetherTheMandateIsShared(): void {
    $mandateID = $this->createMandate();
    $planID = $this->createRecurringContribution($mandateID);

    $isProcessed = NULL;
    manualdirectdebit_membershipextras_preRecurContributionCancellation(['id' => $planID], TRUE, $isProcessed);

    $this->assertNull($isProcessed);
    $this->assertSame('recurring_contribution', $this->getMandateCodeName($mandateID));
  }

  private function getEmptyUsage(): array {
    return [
      'provider' => NULL,
      'has_mandate' => FALSE,
      'has_subscription' => FALSE,
      'used_by' => [],
      'submitted' => [],
    ];
  }

  private function createMandate(string $codeName = 'recurring_contribution'): int {
    $ddCodes = CRM_Core_OptionGroup::values('direct_debit_codes', FALSE, FALSE, FALSE, NULL, 'name');
    // The connector is a singleton. It can still hold a recurring contribution
    // from an earlier test, and would try to link the new mandate to it.
    $connector = CRM_ManualDirectDebit_Hook_MandateContributionConnector::getInstance();
    $refreshProperties = (new ReflectionClass($connector))->getMethod('refreshProperties');
    $refreshProperties->setAccessible(TRUE);
    $refreshProperties->invoke($connector);

    return (int) MandateFabricator::fabricate([
      'entity_id' => $this->contactID,
      'dd_code' => array_search($codeName, $ddCodes),
      'dd_ref' => uniqid('DD'),
      'originator_number' => $this->originatorNumber,
    ])['id'];
  }

  private function createRecurringContribution(?int $mandateID = NULL): int {
    $recurID = (int) RecurringContributionFabricator::fabricate(['contact_id' => $this->contactID])['id'];
    if ($mandateID) {
      CRM_ManualDirectDebit_BAO_RecurrMandateRef::create(['recurr_id' => $recurID, 'mandate_id' => $mandateID]);
    }

    return $recurID;
  }

  private function moveToPaymentProvider(int $recurID): void {
    $processorID = (int) \Civi\Api4\PaymentProcessor::create(FALSE)
      ->addValue('name', 'Provider ' . $recurID)
      ->addValue('title', 'Provider ' . $recurID)
      ->addValue('payment_processor_type_id:name', 'Dummy')
      ->addValue('class_name', 'Payment_Dummy')
      ->addValue('domain_id', 1)
      ->execute()
      ->single()['id'];
    CRM_Core_DAO::executeQuery("UPDATE civicrm_contribution_recur SET payment_processor_id = {$processorID} WHERE id = {$recurID}");
  }

  private function createBatch(string $typeName): int {
    static $count = 0;
    $count++;

    return (int) CRM_ManualDirectDebit_Test_Fabricator_Batch::fabricate([
      'name' => "Direct_Debit_Batch_{$typeName}_{$count}",
      'title' => "Direct Debit Batch {$typeName} {$count}",
      'type_id' => $typeName,
    ])['id'];
  }

  private function createContribution(int $recurID, string $status, ?int $batchID): int {
    $contributionID = (int) civicrm_api3('Contribution', 'create', [
      'contact_id' => $this->contactID,
      'financial_type_id' => 'Member Dues',
      'total_amount' => 10,
      'receive_date' => date('Y-m-d'),
      'payment_instrument_id' => 'direct_debit',
      'contribution_status_id' => 'Pending',
      'is_pay_later' => 1,
      'contribution_recur_id' => $recurID,
    ])['id'];

    if ($status !== 'Pending') {
      CRM_Core_DAO::executeQuery('UPDATE civicrm_contribution SET contribution_status_id = %1 WHERE id = %2', [
        1 => [(int) CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_Contribution', 'contribution_status_id', $status), 'Integer'],
        2 => [$contributionID, 'Integer'],
      ]);
    }
    if ($batchID) {
      CRM_Batch_BAO_EntityBatch::create([
        'entity_table' => 'civicrm_contribution',
        'entity_id' => $contributionID,
        'batch_id' => $batchID,
      ]);
    }

    return $contributionID;
  }

  private function getMandateCodeName(int $mandateID): string {
    $ddCodes = CRM_Core_OptionGroup::values('direct_debit_codes', FALSE, FALSE, FALSE, NULL, 'name');
    $code = CRM_Core_DAO::singleValueQuery('SELECT dd_code FROM ' . MandateStorageManager::DIRECT_DEBIT_TABLE_NAME . ' WHERE id = %1', [
      1 => [$mandateID, 'Integer'],
    ]);

    return $ddCodes[$code];
  }

}
