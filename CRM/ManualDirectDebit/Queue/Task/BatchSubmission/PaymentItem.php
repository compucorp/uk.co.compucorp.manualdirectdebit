<?php

class CRM_ManualDirectDebit_Queue_Task_BatchSubmission_PaymentItem {

  public static function run(CRM_Queue_TaskContext $ctx, $batchTaskItems) {
    $processingStartTime = microtime(TRUE);

    foreach ($batchTaskItems as $batchTaskItem) {
      try {
        if (!empty($batchTaskItem['mandate_id'])) {
          self::updateDDMandate('recurring_contribution', $batchTaskItem['mandate_id']);
        }

        self::recordContributionPayment($batchTaskItem['contribution_id']);
      }
      catch (Exception $e) {
        $errorMessage = 'Failed to process contribution with Id: ' . $batchTaskItem['contribution_id'] . ' - Error message : ' . $e->getMessage();
        $ctx->log->err($errorMessage);
      }
    }

    $totalExecutionTime = (microtime(TRUE) - $processingStartTime);
    $endProcessingMessage = 'Finished processing the task In : ' . $totalExecutionTime . 'Seconds';
    $ctx->log->info($endProcessingMessage);

    return TRUE;
  }

  /**
   * Updates Direct Debits Mandates code.
   *
   * @param string $codeName
   * @param string $mandateId
   */
  private static function updateDDMandate($codeName, $mandateId) {
    $ddCodes = CRM_Core_OptionGroup::values('direct_debit_codes', FALSE, FALSE, FALSE, NULL, 'name');
    $query = 'UPDATE civicrm_value_dd_mandate SET civicrm_value_dd_mandate.dd_code = "' . array_search($codeName, $ddCodes) . '" WHERE civicrm_value_dd_mandate.id = ' . $mandateId;
    CRM_Core_DAO::executeQuery($query);
  }

  /**
   * Records a payment for what is still open on the contribution.
   *
   * The payment completes the order, as any other payment does, so the
   * memberships and event registrations on the contribution are updated too.
   * Setting the contribution's status to Completed doesn't do that.
   *
   * The file for the bank has every contribution in the batch, whatever its
   * status. So one that was Failed is paid too.
   *
   * Batches don't send receipts.
   *
   * @param int $contributionId
   */
  private static function recordContributionPayment($contributionId) {
    $contribution = \Civi\Api4\Contribution::get(FALSE)
      ->addSelect('contribution_status_id:name', 'total_amount')
      ->addWhere('id', '=', $contributionId)
      // Without this, a contribution in test mode isn't found.
      ->addWhere('is_test', 'IN', [TRUE, FALSE])
      ->execute()
      ->first();
    if (!is_array($contribution)) {
      throw new CRM_Core_Exception("Contribution {$contributionId} in the batch doesn't exist");
    }
    if ($contribution['contribution_status_id:name'] === 'Completed') {
      // Paid in another way after it was added to the batch.
      return;
    }

    $openBalance = CRM_Contribute_BAO_Contribution::getContributionBalance($contributionId);
    if ($openBalance > 0) {
      civicrm_api3('Payment', 'create', [
        'contribution_id' => $contributionId,
        'total_amount' => $openBalance,
        'payment_instrument_id' => 'direct_debit',
        'trxn_date' => date('YmdHis'),
        'is_send_contribution_notification' => 0,
      ]);
      return;
    }

    if ((float) $contribution['total_amount'] !== 0.0) {
      // E.g. it was overpaid. A person has to look at it.
      throw new CRM_Core_Exception("It is {$contribution['contribution_status_id:name']} and has nothing left to pay, so no payment was recorded");
    }

    // A free contribution has nothing to pay, but its order still completes.
    civicrm_api3('Contribution', 'completetransaction', [
      'id' => $contributionId,
      'payment_instrument_id' => 'direct_debit',
      'is_email_receipt' => 0,
    ]);
  }

}
