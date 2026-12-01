<?php

use CRM_ManualDirectDebit_Test_Fabricator_Batch as BatchFabricator;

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
