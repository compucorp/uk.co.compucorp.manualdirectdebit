<?php
use CRM_ManualDirectDebit_Batch_BatchHandler as BatchHandler;

/**
 * This class contains all the function that are called using AJAX
 */
class CRM_ManualDirectDebit_Page_AJAX {

  /**
   * Prepares Direct Debit mandates' transactions items
   *
   * @return string
   */
  public static function getInstructionTransactionsList() {
    CRM_ManualDirectDebit_Common_Permission::assertCanManageBatchesForAjax();

    $sortMapper = [
      0 => '',
      1 => 'id',
      2 => 'name',
      3 => 'sort_code',
      4 => 'account_number',
      5 => 'amount',
      6 => 'reference_number',
      7 => 'transaction_type',
    ];

    $sEcho = CRM_Utils_Request::retrieveValue('sEcho', 'Integer');
    $return = CRM_Utils_Request::retrieveValue('return', 'Boolean', FALSE);
    $offset = CRM_Utils_Request::retrieveValue('iDisplayStart', 'Integer', 0);
    $rowCount = CRM_Utils_Request::retrieveValue('iDisplayLength', 'Integer', 25);
    $context = CRM_Utils_Request::retrieveValue('context', 'String', NULL);
    $entityID = CRM_Utils_Request::retrieveValue('entityID', 'Positive', NULL, TRUE);
    $entityTable = self::getEntityTable(CRM_Utils_Request::retrieveValue('entityTable', 'String', NULL));
    $notPresent = CRM_Utils_Request::retrieveValue('notPresent', 'String', NULL);

    $batch = (new BatchHandler($entityID));
    if ($batch->getBatchType() == BatchHandler::BATCH_TYPE_PAYMENTS) {
      $sortMapper[] = 'receive_date';
    }

    $sort = CRM_Utils_Array::value(CRM_Utils_Request::retrieveValue('iSortCol_0', 'Integer', NULL), $sortMapper);
    $sortOrder = CRM_Utils_Type::validate(
      CRM_Utils_Request::retrieveValue('sSortDir_0', 'String', 'asc'),
      'MysqlOrderByDirection',
      FALSE
    ) ?: 'asc';

    $params = $_POST;

    if ($sort && $sortOrder) {
      $params['sortBy'] = $sort . ' ' . $sortOrder;
    }

    $params['page'] = ($offset / $rowCount) + 1;
    $params['rp'] = $rowCount;

    $params['context'] = $context;
    $params['offset'] = $offset;
    $params['rowCount'] = $params['rp'];
    $params['sort'] = CRM_Utils_Array::value('sortBy', $params);
    $params['total'] = 0;
    $params['entityTable'] = $entityTable;

    $batchTransaction = new CRM_ManualDirectDebit_Batch_Transaction($entityID, $params, [], [], $notPresent);
    $batchTransaction->addReturnValues(['id' => $params['entityTable'] . '.id as id']);

    $mandateItems = $batchTransaction->getRows();

    $iFilteredTotal = $iTotal = $batchTransaction->getTotalNumber();

    $selectorElements = [
      'check',
      'contact_id',
      'name',
      'sort_code',
      'account_number',
      'amount',
      'reference_number',
      'transaction_type',
    ];

    if ($batch->getBatchType() == BatchHandler::BATCH_TYPE_PAYMENTS) {
      $selectorElements[] = 'receive_date';
    }
    $selectorElements[] = 'action';

    if ($return) {
      return CRM_Utils_JSON::encodeDataTableSelector($mandateItems, $sEcho, $iTotal, $iFilteredTotal, $selectorElements);
    }
    CRM_Utils_System::setHttpHeader('Content-Type', 'application/json');
    echo self::encodeDataTableSelector($mandateItems, $sEcho, $iTotal, $iFilteredTotal, $selectorElements);
    CRM_Utils_System::civiExit();
  }

  /**
   * Generates string for DataTable.js library
   *
   * @param array $params
   *   Associated array of row elements.
   * @param int $sEcho
   *   Datatable needs this to make it more secure.
   * @param int $iTotal
   *   Total records.
   * @param int $iFilteredTotal
   *   Total records on a page.
   * @param array $selectorElements
   *   Selector elements.
   *
   * @return string
   */
  private static function encodeDataTableSelector($params, $sEcho, $iTotal, $iFilteredTotal, $selectorElements) {
    $sOutput = '{';
    $sOutput .= '"sEcho": ' . intval($sEcho) . ', ';
    $sOutput .= '"iTotalRecords": ' . $iTotal . ', ';
    $sOutput .= '"iTotalDisplayRecords": ' . $iFilteredTotal . ', ';
    $sOutput .= '"aaData": [ ';
    foreach ((array) $params as $key => $value) {
      $addcomma = FALSE;
      $sOutput .= "{";
      foreach ($selectorElements as $element) {
        if ($addcomma) {
          $sOutput .= ",";
        }
        // CRM-7130 --lets addslashes to only double quotes,
        // since we are using it to quote the field value.
        // str_replace helps to provide a break for new-line
        $sOutput .= '"' . $element . '" :"' . addcslashes(str_replace([
          "\r\n",
          "\n",
          "\r",
        ], '<br />', $value[$element]), '"\\') . '"';

        // remove extra spaces and tab character that breaks dataTable CRM-12551
        $sOutput = preg_replace("/\s+/", " ", $sOutput);
        $addcomma = TRUE;
      }
      $sOutput .= "},";
    }
    $sOutput = substr_replace($sOutput, "", -1);
    $sOutput .= '] }';

    return $sOutput;
  }

  /**
   * Callback to perform action on batch records.
   */
  public static function bulkAssignRemove() {
    CRM_ManualDirectDebit_Common_Permission::assertCanManageBatchesForAjax();

    $mandatesIDs = (array) CRM_Utils_Request::retrieveValue('ID', 'Memo', []);
    $entityID = CRM_Utils_Request::retrieveValue('entityID', 'Positive', NULL, TRUE);
    $actions = CRM_Utils_Request::retrieveValue('actions', 'String');
    $entityTable = self::getEntityTable(CRM_Utils_Request::retrieveValue('entityTable', 'String', NULL));

    foreach ($mandatesIDs as $key => $value) {
      if ((substr($value, 0, 7) == "mark_x_" && $actions == 'Assign') || (substr($value, 0, 7) == "mark_y_" && $actions == 'Remove')) {
        $mandates = explode("_", $value);
        $mandatesIDs[$key] = $mandates[2];
      }
      $mandatesIDs[$key] = CRM_Utils_Type::validate($mandatesIDs[$key], 'Positive', FALSE);
    }
    $mandatesIDs = array_filter($mandatesIDs);

    foreach ($mandatesIDs as $key => $value) {

      if ($actions == 'Remove' || $actions == 'Assign') {
        $params = [
          'entity_id' => $value,
          'entity_table' => $entityTable,
          'batch_id' => $entityID,
        ];
        if ($actions == 'Assign') {
          $updated = CRM_Batch_BAO_EntityBatch::create($params);
        }
        else {
          $record = \Civi\Api4\EntityBatch::get(FALSE)
            ->addSelect('id')
            ->addWhere('entity_id', '=', $value)
            ->addWhere('entity_table', '=', $entityTable)
            ->addWhere('batch_id', '=', $entityID)
            ->execute()
            ->first();
          if ($record['id']) {
            $updated = CRM_Batch_BAO_EntityBatch::deleteRecord(['id' => $record['id']]);
          }
        }
      }
    }
    if (!empty($updated)) {
      $status = ['status' => 'record-updated-success'];
    }
    else {
      $status = ['status' => ts('Can not %1 mandate', [1 => $actions])];
    }
    CRM_Utils_JSON::output($status);
  }

  /**
   * Callback to perform action on batch records.
   */
  public static function assignRemove() {
    CRM_ManualDirectDebit_Common_Permission::assertCanManageBatchesForAjax();

    $op = CRM_Utils_Request::retrieveValue('op', 'String');
    $recordBAO = CRM_Utils_Request::retrieveValue('recordBAO', 'String');

    $records = [];
    foreach (CRM_Utils_Request::retrieveValue('records', 'String', []) as $record) {
      $recordID = CRM_Utils_Type::escape($record, 'Positive', FALSE);
      if ($recordID) {
        $records[] = $recordID;
      }
    }

    $entityID = CRM_Utils_Request::retrieveValue('entityID', 'Positive');
    $methods = [
      'assign' => 'create',
      'remove' => 'del',
      // CRM_Batch_BAO_Batch::create() is deprecated in favour of writeRecord().
      'discard' => 'writeRecord',
    ];

    // Only these BAO classes may be changed through this endpoint, and
    // each operation is tied to the one class it is meant for.
    $allowedBAOs = [
      'assign' => 'CRM_Batch_BAO_EntityBatch',
      'remove' => 'CRM_Batch_BAO_EntityBatch',
      'discard' => 'CRM_Batch_BAO_Batch',
    ];

    $response = ['status' => 'record-updated-fail'];
    if (isset($allowedBAOs[$op]) && $recordBAO === $allowedBAOs[$op]) {
      foreach ($records as $recordID) {
        $params = [];
        switch ($op) {
          case 'assign':
          case 'remove':
            $params = [
              'entity_id' => $recordID,
              'entity_table' => 'civicrm_value_dd_mandate',
              'batch_id' => $entityID,
            ];
            break;

          case 'discard':
            $batchStatus = CRM_Core_PseudoConstant::get('CRM_Batch_DAO_Batch', 'status_id', ['labelColumn' => 'name']);
            $params['status_id'] = CRM_Utils_Array::key('Discarded', $batchStatus);
            $session = CRM_Core_Session::singleton();
            $params['modified_date'] = date('YmdHis');
            $params['modified_id'] = $session->get('userID');
            $params['id'] = $recordID;
            break;
        }

        if (method_exists($recordBAO, $methods[$op]) && !empty($params)) {
          $updated = call_user_func_array([
            $recordBAO,
            $methods[$op],
          ], [& $params]);
          if ($updated) {
            $redirectStatus = $updated->status_id;
            $response = [
              'status' => 'record-updated-success',
              'status_id' => $redirectStatus,
            ];
          }
        }
      }
    }
    CRM_Utils_JSON::output($response);
  }

  /**
   * Exports batch items to csv.
   */
  public static function export() {
    CRM_ManualDirectDebit_Common_Permission::assertCanManageBatchesForAjax();

    $id = CRM_Utils_Request::retrieveValue('id', 'Positive', NULL, TRUE);
    $batch = new BatchHandler($id);
    $batch->createExportFile();
  }

  /**
   * Gets the batch entity table from the request, if it is one we support.
   *
   * @param string|null $entityTable
   *
   * @return string
   *
   * @throws CRM_Core_Exception
   */
  private static function getEntityTable($entityTable) {
    if (empty($entityTable)) {
      return CRM_ManualDirectDebit_Batch_Transaction::DD_MANDATE_TABLE;
    }

    if (!in_array($entityTable, CRM_ManualDirectDebit_Batch_Transaction::ENTITY_TABLES, TRUE)) {
      throw new CRM_Core_Exception('Invalid entity table');
    }

    return $entityTable;
  }

}
