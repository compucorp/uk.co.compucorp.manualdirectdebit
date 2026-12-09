<?php

use CRM_ManualDirectDebit_Test_Fabricator_Batch as BatchFabricator;
use CRM_ManualDirectDebit_Test_Fabricator_Mandate as MandateFabricator;
use CRM_ManualDirectDebit_Test_Fabricator_OriginatorNumber as OriginatorNumberFabricator;
use CRM_ManualDirectDebit_Test_Fabricator_Setting as SettingFabricator;

require_once __DIR__ . '/../../../BaseHeadlessTest.php';

/**
 * Permission tests for CRM_ManualDirectDebit_Page_AJAX.
 *
 * @group headless
 */
class CRM_ManualDirectDebit_Page_AJAXTest extends BaseHeadlessTest {

  /**
   * Request values set by a test, restored in tearDown().
   *
   * @var array
   */
  private $originalRequest;

  public function setUp(): void {
    parent::setUp();
    $this->originalRequest = $_REQUEST;
    $this->clearMandateContributionConnectorProperties();
  }

  /**
   * Clears what the mandate contribution connector kept from earlier tests.
   *
   * It is a singleton, so a contribution set up by an earlier test would
   * otherwise be linked to the mandates created here.
   */
  private function clearMandateContributionConnectorProperties() {
    $connector = CRM_ManualDirectDebit_Hook_MandateContributionConnector::getInstance();
    $method = (new ReflectionClass($connector))->getMethod('refreshProperties');
    $method->setAccessible(TRUE);
    $method->invoke($connector);
  }

  public function tearDown(): void {
    $_REQUEST = $this->originalRequest;
    $_GET = $_POST = [];
    parent::tearDown();
  }

  /**
   * Provides the AJAX methods that must be restricted.
   *
   * @return array
   */
  public function ajaxMethodsProvider() {
    return [
      ['getInstructionTransactionsList'],
      ['bulkAssignRemove'],
      ['assignRemove'],
      ['export'],
    ];
  }

  /**
   * A user with only "access CiviCRM" is denied by every AJAX method.
   *
   * @dataProvider ajaxMethodsProvider
   */
  public function testAjaxMethodIsDeniedWithoutManagePermission($method) {
    $this->setPermissions(['access CiviCRM', 'access AJAX API']);

    $output = $this->callAjax($method);

    $this->assertEquals(1, $output['is_error']);
  }

  /**
   * Each of the manage permissions is enough on its own.
   */
  public function testCanManageBatchesAcceptsAnyManagePermission() {
    foreach (CRM_ManualDirectDebit_Common_Permission::MANAGE_BATCHES_PERMISSIONS as $permission) {
      $this->setPermissions(['access CiviCRM', $permission]);
      $this->assertTrue(CRM_ManualDirectDebit_Common_Permission::canManageBatches(), $permission);
    }

    $this->setPermissions(['access CiviCRM']);
    $this->assertFalse(CRM_ManualDirectDebit_Common_Permission::canManageBatches());
  }

  /**
   * Discard with the Batch BAO still works for a batch manager.
   */
  public function testAssignRemoveDiscardsBatchForManager() {
    $this->setPermissions(['access CiviCRM', 'can manage direct debit batches']);
    $batch = BatchFabricator::fabricate(['status_id' => 1, 'name' => 'Direct_Debit_Batch_Discard']);

    $output = $this->callAjax('assignRemove', [
      'op' => 'discard',
      'recordBAO' => 'CRM_Batch_BAO_Batch',
      'records' => [$batch['id']],
    ]);

    $this->assertEquals('record-updated-success', $output['status']);
    $this->assertEquals('Discarded', $this->getBatchStatusName($batch['id']));
  }

  /**
   * A BAO other than the one tied to the operation is rejected.
   *
   * @dataProvider disallowedBaoProvider
   */
  public function testAssignRemoveRejectsDisallowedBao($op, $recordBAO) {
    $this->setPermissions(['access CiviCRM', 'can manage direct debit batches']);
    $batch = BatchFabricator::fabricate(['status_id' => 1, 'name' => 'Direct_Debit_Batch_Bao']);

    $output = $this->callAjax('assignRemove', [
      'op' => $op,
      'recordBAO' => $recordBAO,
      'records' => [$batch['id']],
      'entityID' => $batch['id'],
    ]);

    $this->assertEquals('record-updated-fail', $output['status']);
    $this->assertEquals('Open', $this->getBatchStatusName($batch['id']));
  }

  /**
   * @return array
   */
  public function disallowedBaoProvider() {
    return [
      ['discard', 'CRM_Contribute_BAO_Contribution'],
      ['discard', 'CRM_Batch_BAO_EntityBatch'],
      ['assign', 'CRM_Batch_BAO_Batch'],
      ['remove', 'CRM_Contact_BAO_Contact'],
    ];
  }

  /**
   * The mandate list still sorts by a column in either direction.
   *
   * @dataProvider sortDirectionProvider
   */
  public function testInstructionListSortsByColumn($direction) {
    $this->setPermissions(['access CiviCRM', 'can manage direct debit batches']);
    $batch = $this->fabricateInstructionsBatch();

    $output = $this->getInstructionList([
      'entityID' => $batch['id'],
      'iSortCol_0' => 2,
      'sSortDir_0' => $direction,
    ]);

    $this->assertArrayHasKey('aaData', $output);
  }

  /**
   * @return array
   */
  public function sortDirectionProvider() {
    return [['asc'], ['desc'], ['DESC']];
  }

  /**
   * The mandate list is ordered by the requested column and direction.
   */
  public function testInstructionListOrdersRowsByRequestedSort() {
    $this->setPermissions(['access CiviCRM', 'can manage direct debit batches']);
    SettingFabricator::fabricate();
    // Both mandates share one originator number: the fabricator would
    // otherwise try to create the same option value twice.
    $originatorNumber = OriginatorNumberFabricator::fabricate()['values'][0]['value'];
    MandateFabricator::fabricate([
      'account_holder_name' => 'Aaron Sorttest',
      'originator_number' => $originatorNumber,
    ]);
    MandateFabricator::fabricate([
      'account_holder_name' => 'Zoe Sorttest',
      'originator_number' => $originatorNumber,
    ]);
    $batch = $this->fabricateInstructionsBatch();

    foreach (['asc' => TRUE, 'desc' => FALSE] as $direction => $aaronFirst) {
      $_REQUEST = $_POST = [
        'return' => 1,
        'entityID' => $batch['id'],
        'entityTable' => CRM_ManualDirectDebit_Batch_Transaction::DD_MANDATE_TABLE,
        'notPresent' => 1,
        'iSortCol_0' => 2,
        'sSortDir_0' => $direction,
      ];
      $json = CRM_ManualDirectDebit_Page_AJAX::getInstructionTransactionsList();

      $aaron = strpos($json, 'Aaron Sorttest');
      $zoe = strpos($json, 'Zoe Sorttest');
      $this->assertNotFalse($aaron, $json);
      $this->assertNotFalse($zoe, $json);
      $this->assertSame($aaronFirst, $aaron < $zoe, "Sorted $direction: $json");
    }
  }

  /**
   * The payments batch list still sorts by receive date.
   */
  public function testPaymentsListSortsByReceiveDate() {
    $this->setPermissions(['access CiviCRM', 'can manage direct debit batches']);
    $batch = $this->fabricateBatch(CRM_ManualDirectDebit_Batch_BatchHandler::BATCH_TYPE_PAYMENTS);

    $output = $this->getInstructionList([
      'entityID' => $batch['id'],
      'entityTable' => 'civicrm_contribution',
      // Column 8 is the receive date, which only payments batches have.
      'iSortCol_0' => 8,
      'sSortDir_0' => 'desc',
    ]);

    $this->assertArrayHasKey('aaData', $output);
  }

  /**
   * Bulk assign and remove still add and take mandates off a batch.
   *
   * Record IDs that are not positive integers are skipped.
   */
  public function testBulkAssignRemoveAddsAndRemovesMandates() {
    $this->setPermissions(['access CiviCRM', 'can manage direct debit batches']);
    $mandate = MandateFabricator::fabricate();
    $batch = $this->fabricateInstructionsBatch();
    $request = [
      'entityID' => $batch['id'],
      'entityTable' => CRM_ManualDirectDebit_Batch_Transaction::DD_MANDATE_TABLE,
    ];

    $output = $this->callAjax('bulkAssignRemove', $request + [
      'actions' => 'Assign',
      'ID' => ['mark_x_' . $mandate['id'], 'mark_x_1 OR 1=1'],
    ]);
    $this->assertEquals('record-updated-success', $output['status']);
    $this->assertEquals(1, $this->countBatchEntries($batch['id']));

    $output = $this->callAjax('bulkAssignRemove', $request + [
      'actions' => 'Remove',
      'ID' => ['mark_y_' . $mandate['id']],
    ]);
    $this->assertEquals('record-updated-success', $output['status']);
    $this->assertEquals(0, $this->countBatchEntries($batch['id']));
  }

  /**
   * Export refuses a batch ID that is not a positive integer.
   */
  public function testExportRejectsNonNumericBatchId() {
    $this->setPermissions(['access CiviCRM', 'can manage direct debit batches']);
    $batch = $this->fabricateInstructionsBatch();

    $this->expectException(CRM_Core_Exception::class);

    $this->callAjax('export', ['id' => $batch['id'] . ' OR 1=1']);
  }

  /**
   * A sort direction that is not asc or desc is not put into the SQL.
   *
   * Before the fix this subquery on a missing table made the query fail.
   */
  public function testInstructionListIgnoresInvalidSortDirection() {
    $this->setPermissions(['access CiviCRM', 'can manage direct debit batches']);
    $batch = $this->fabricateInstructionsBatch();

    $output = $this->getInstructionList([
      'entityID' => $batch['id'],
      'iSortCol_0' => 2,
      'sSortDir_0' => 'asc, (SELECT 1 FROM civicrm_no_such_table)',
    ]);

    $this->assertArrayHasKey('aaData', $output);
  }

  /**
   * A batch ID that is not a positive integer is refused.
   */
  public function testInstructionListRejectsNonNumericBatchId() {
    $this->setPermissions(['access CiviCRM', 'can manage direct debit batches']);
    $batch = $this->fabricateInstructionsBatch();

    $this->expectException(CRM_Core_Exception::class);

    $this->getInstructionList(['entityID' => $batch['id'] . ' OR 1=1']);
  }

  /**
   * An entity table other than the mandate or contribution table is refused.
   *
   * @dataProvider ajaxMethodsWithEntityTableProvider
   */
  public function testRejectsUnknownEntityTable($method) {
    $this->setPermissions(['access CiviCRM', 'can manage direct debit batches']);
    $batch = $this->fabricateInstructionsBatch();

    $this->expectException(CRM_Core_Exception::class);

    $this->callAjax($method, [
      'entityID' => $batch['id'],
      'entityTable' => "civicrm_contribution' OR '1'='1",
      'actions' => 'Assign',
      'ID' => ['mark_x_1'],
    ]);
  }

  /**
   * @return array
   */
  public function ajaxMethodsWithEntityTableProvider() {
    return [['getInstructionTransactionsList'], ['bulkAssignRemove']];
  }

  /**
   * Creates an open Direct Debit instructions batch.
   *
   * @return array
   */
  private function fabricateInstructionsBatch() {
    return $this->fabricateBatch(CRM_ManualDirectDebit_Batch_BatchHandler::BATCH_TYPE_INSTRUCTIONS);
  }

  /**
   * Creates an open Direct Debit batch of a type.
   *
   * @param string $batchTypeName
   *
   * @return array
   */
  private function fabricateBatch($batchTypeName) {
    return BatchFabricator::fabricate([
      'name' => 'Direct_Debit_Batch_' . $batchTypeName,
      'type_id' => civicrm_api3('OptionValue', 'getvalue', [
        'return' => 'value',
        'option_group_id' => 'batch_type',
        'name' => $batchTypeName,
      ]),
    ]);
  }

  /**
   * Counts the mandates on a batch.
   *
   * @param int $batchId
   *
   * @return int
   */
  private function countBatchEntries($batchId) {
    return (int) CRM_Core_DAO::singleValueQuery(
      'SELECT COUNT(*) FROM civicrm_entity_batch WHERE batch_id = %1 AND entity_table = %2',
      [
        1 => [$batchId, 'Integer'],
        2 => [CRM_ManualDirectDebit_Batch_Transaction::DD_MANDATE_TABLE, 'String'],
      ]
    );
  }

  /**
   * Gets the mandate list for a batch, as the batch screen requests it.
   *
   * @param array $request
   *
   * @return array
   */
  private function getInstructionList(array $request) {
    $_REQUEST = $_POST = $request + [
      'return' => 1,
      'entityTable' => CRM_ManualDirectDebit_Batch_Transaction::DD_MANDATE_TABLE,
      'notPresent' => 1,
    ];

    return json_decode(CRM_ManualDirectDebit_Page_AJAX::getInstructionTransactionsList(), TRUE);
  }

  /**
   * Gets a batch's status name.
   *
   * @param int $batchId
   *
   * @return string
   */
  private function getBatchStatusName($batchId) {
    $batch = \Civi\Api4\Batch::get(FALSE)
      ->addSelect('status_id:name')
      ->addWhere('id', '=', $batchId)
      ->execute()
      ->first();
    // assertIsArray() is not available in PHPUnit 5, which CI runs.
    $this->assertTrue(is_array($batch), "Batch $batchId not found.");

    return $batch['status_id:name'];
  }

  /**
   * Sets the current user's permissions.
   *
   * @param array $permissions
   */
  private function setPermissions(array $permissions) {
    CRM_Core_Config::singleton()->userPermissionClass->permissions = $permissions;
  }

  /**
   * Calls an AJAX method and returns its JSON response.
   *
   * In unit tests CRM_Utils_JSON::output() does not print anything: it
   * throws PrematureExitException with the response as its errorData.
   *
   * @param string $method
   * @param array $request
   *
   * @return array
   */
  private function callAjax($method, array $request = []) {
    $_REQUEST = $_POST = $request;

    try {
      CRM_ManualDirectDebit_Page_AJAX::$method();
    }
    catch (CRM_Core_Exception_PrematureExitException $e) {
      return $e->errorData;
    }

    $this->fail("$method did not end with a JSON response.");
  }

}
