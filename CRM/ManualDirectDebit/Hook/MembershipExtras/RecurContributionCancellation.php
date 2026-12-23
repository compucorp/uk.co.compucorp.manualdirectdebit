<?php

use CRM_ManualDirectDebit_Batch_BatchHandler as BatchHandler;
use CRM_ManualDirectDebit_BAO_RecurrMandateRef as RecurrMandateRef;
use CRM_ManualDirectDebit_Common_MandateStorageManager as MandateStorageManager;

/**
 * Answers Membership Extras when staff cancel a recurring contribution.
 *
 * Membership Extras decides whether anything else uses the mandate. When
 * nothing does, the mandate is set to 0C, so staff can tell the bank in the
 * next cancellations batch.
 */
class CRM_ManualDirectDebit_Hook_MembershipExtras_RecurContributionCancellation {

  /**
   * @var array
   */
  private $recurContribution;

  /**
   * @var int|null
   */
  private $mandateID;

  /**
   * The recurring contributions that use the mandate.
   *
   * @var int[]
   */
  private $usedBy = [];

  /**
   * A plan that moved to a payment provider, for example GoCardless, keeps the
   * link to its old mandate. That provider answers for it, not this class.
   */
  public function __construct(array $recurContribution) {
    $this->recurContribution = $recurContribution;
    $mandateID = RecurrMandateRef::getMandateIdForRecurringContribution($recurContribution['id']);
    $usedBy = $mandateID ? $this->getRecurringContributionsUsingTheMandate((int) $mandateID) : [];
    if (in_array((int) $recurContribution['id'], $usedBy, TRUE)) {
      $this->mandateID = (int) $mandateID;
      $this->usedBy = $usedBy;
    }
  }

  /**
   * Says what uses the mandate. It only reads.
   *
   * @param array $usage
   *   See hook_membershipextras_recurContributionMandateUsage().
   */
  public function describeUsage(array &$usage): void {
    if ($this->mandateID === NULL) {
      return;
    }

    $usage['provider'] = 'manual_direct_debit';
    $usage['has_mandate'] = TRUE;
    $usage['has_subscription'] = FALSE;
    $usage['used_by'] = $this->usedBy;
    $usage['submitted'] = $this->getContributionsInAPaymentsBatch();
  }

  /**
   * Sets the mandate to 0C when nothing else uses it.
   *
   * An older Membership Extras doesn't say whether the mandate is shared.
   * Then nothing is done, as before.
   *
   * @param bool|null $isProcessed
   */
  public function cancel(&$isProcessed): void {
    if ($this->mandateID === NULL || !array_key_exists('is_mandate_shared', $this->recurContribution)) {
      return;
    }

    if (empty($this->recurContribution['is_mandate_shared'])) {
      $this->setMandateToCancelled();
    }
    $isProcessed = TRUE;
  }

  /**
   * Gets what is linked to the mandate and is not paid through a provider.
   *
   * @return int[]
   */
  private function getRecurringContributionsUsingTheMandate(int $mandateID): array {
    $result = CRM_Core_DAO::executeQuery(
      'SELECT DISTINCT ref.recurr_id
         FROM ' . RecurrMandateRef::DIRECT_DEBIT_RECURRING_CONTRIBUTION_NAME . " ref
   INNER JOIN civicrm_contribution_recur cr ON cr.id = ref.recurr_id
    LEFT JOIN civicrm_payment_processor pp ON pp.id = cr.payment_processor_id
        WHERE ref.mandate_id = %1 AND (pp.id IS NULL OR pp.class_name = 'Payment_Manual')",
      [1 => [$mandateID, 'Integer']]
    );

    $recurIDs = [];
    while ($result->fetch()) {
      $recurIDs[] = (int) $result->recurr_id;
    }

    return $recurIDs;
  }

  /**
   * Gets the unpaid contributions already added to a payments batch.
   *
   * They are still collected when the batch is submitted, so staff are told.
   * A discarded batch keeps its contributions, but is never submitted.
   *
   * @return int[][]
   *   Contribution IDs, keyed by recurring contribution ID.
   */
  private function getContributionsInAPaymentsBatch(): array {
    $recurIDs = array_merge(
      [(int) $this->recurContribution['id']],
      array_map('intval', $this->recurContribution['also_cancelling'] ?? [])
    );

    $result = CRM_Core_DAO::executeQuery(
      "SELECT DISTINCT c.id, c.contribution_recur_id
         FROM civicrm_contribution c
   INNER JOIN civicrm_entity_batch eb ON eb.entity_id = c.id AND eb.entity_table = 'civicrm_contribution'
   INNER JOIN civicrm_batch b ON b.id = eb.batch_id
        WHERE c.contribution_recur_id IN (%1)
          AND b.type_id = %2
          AND b.status_id <> %4
          AND c.contribution_status_id IN (%3)
     ORDER BY c.id",
      [
        1 => [implode(',', $recurIDs), 'CommaSeparatedIntegers'],
        2 => [$this->getPaymentsBatchTypeID(), 'Integer'],
        3 => [implode(',', $this->getUnpaidStatusIDs()), 'CommaSeparatedIntegers'],
        4 => [(int) CRM_Core_PseudoConstant::getKey('CRM_Batch_BAO_Batch', 'status_id', 'Discarded'), 'Integer'],
      ]
    );

    $contributionIDs = [];
    while ($result->fetch()) {
      $contributionIDs[(int) $result->contribution_recur_id][] = (int) $result->id;
    }

    return $contributionIDs;
  }

  private function getPaymentsBatchTypeID(): int {
    return (int) CRM_Core_PseudoConstant::getKey('CRM_Batch_BAO_Batch', 'type_id', BatchHandler::BATCH_TYPE_PAYMENTS);
  }

  private function getUnpaidStatusIDs(): array {
    return array_map(
      fn($name) => (int) CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_Contribution', 'contribution_status_id', $name),
      ['Pending', 'Partially paid']
    );
  }

  /**
   * The cancellations batch then lists the mandate.
   */
  private function setMandateToCancelled(): void {
    $ddCodes = CRM_Core_OptionGroup::values('direct_debit_codes', FALSE, FALSE, FALSE, NULL, 'name');
    $cancelCode = array_search(MandateStorageManager::DD_CODE_NAME_CANCELDIRECTDEBIT, $ddCodes);
    if ($cancelCode === FALSE) {
      throw new CRM_Core_Exception('The direct debit code for cancelling a mandate is missing.');
    }

    CRM_Core_DAO::executeQuery(
      'UPDATE ' . MandateStorageManager::DIRECT_DEBIT_TABLE_NAME . ' SET dd_code = %1 WHERE id = %2',
      [
        1 => [$cancelCode, 'String'],
        2 => [$this->mandateID, 'Integer'],
      ]
    );
  }

}
