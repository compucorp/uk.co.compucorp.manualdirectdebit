<?php

use CRM_ManualDirectDebit_Common_MandateStorageManager as MandateStorageManager;

class CRM_ManualDirectDebit_Queue_Task_BatchSubmission_InstructionItem {

  public static function run(CRM_Queue_TaskContext $ctx, $batchTaskItems) {
    $processingStartTime = microtime(TRUE);

    foreach ($batchTaskItems as $batchTaskItem) {
      try {
        MandateStorageManager::updateCodeUnlessCancelled((int) $batchTaskItem['mandate_id'], 'first_time_payment');
      }
      catch (Exception $e) {
        $errorMessage = 'Failed to process mandate with Id: ' . $batchTaskItem['mandate_id'] . ' - Error message : ' . $e->getMessage();
        $ctx->log->err($errorMessage);
      }
    }

    $totalExecutionTime = (microtime(TRUE) - $processingStartTime);
    $endProcessingMessage = 'Finished processing the task In : ' . $totalExecutionTime . 'Seconds';
    $ctx->log->info($endProcessingMessage);

    return TRUE;
  }

}
