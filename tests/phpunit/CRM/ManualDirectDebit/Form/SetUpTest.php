<?php

use CRM_ManualDirectDebit_Test_Fabricator_Contact as ContactFabricator;
use CRM_ManualDirectDebit_Test_Fabricator_Contribution as ContributionFabricator;
use CRM_ManualDirectDebit_Test_Fabricator_OriginatorNumber as OriginatorNumberFabricator;
use CRM_ManualDirectDebit_Test_Fabricator_RecurringContribution as RecurringContributionFabricator;
use CRM_ManualDirectDebit_Test_Fabricator_Setting as SettingFabricator;

require_once __DIR__ . '/../../../BaseHeadlessTest.php';

/**
 * Tests who can use the public Direct Debit setup form.
 *
 * @group headless
 */
class CRM_ManualDirectDebit_Form_SetUpTest extends BaseHeadlessTest {

  /**
   * Contact the contribution belongs to.
   *
   * @var array
   */
  private $contact;

  /**
   * Pending contribution in a payment plan.
   *
   * @var array
   */
  private $contribution;

  /**
   * Request superglobals saved before each test.
   *
   * @var array
   */
  private $originalRequest;

  public function setUp(): void {
    parent::setUp();
    $this->originalRequest = [$_GET, $_POST, $_REQUEST];
    $this->contact = ContactFabricator::fabricate();
    $recurringContribution = RecurringContributionFabricator::fabricate([
      'contact_id' => $this->contact['id'],
      'payment_processor_id' => civicrm_api3('PaymentProcessor', 'getvalue', [
        'return' => 'id',
        'name' => 'Direct Debit',
        'is_test' => 0,
      ]),
    ]);
    $this->contribution = ContributionFabricator::fabricate([
      'contact_id' => $this->contact['id'],
      'contribution_recur_id' => $recurringContribution['id'],
    ]);
    $this->setPermissions(['profile create']);
  }

  public function tearDown(): void {
    [$_GET, $_POST, $_REQUEST] = $this->originalRequest;
    CRM_Core_Session::singleton()->set('userID', NULL);
    parent::tearDown();
  }

  /**
   * Test a logged-out visitor without a checksum is sent to log in.
   *
   * The UnitTests user system has no login page, so the redirect shows up as
   * its getLoginURL() exception.
   */
  public function testRedirectsLoggedOutVisitorWithoutChecksumToLogin() {
    $this->expectExceptionMessage('getLoginURL');

    $this->buildForm(['contribution_id' => $this->contribution['id']]);
  }

  /**
   * Test the contact can use the form with their checksum.
   */
  public function testShowsFormWithContactChecksum() {
    $form = $this->buildForm([
      'contribution_id' => $this->contribution['id'],
      'cs' => CRM_Contact_BAO_Contact_Utils::generateChecksum($this->contact['id']),
    ]);

    $this->assertTrue($form->elementExists('bank_account_number'));
  }

  /**
   * Test the contact can use the form when logged in.
   */
  public function testShowsFormForLoggedInContact() {
    CRM_Core_Session::singleton()->set('userID', $this->contact['id']);

    $form = $this->buildForm(['contribution_id' => $this->contribution['id']]);

    $this->assertTrue($form->elementExists('bank_account_number'));
  }

  /**
   * Test staff who can edit contributions can use the form.
   */
  public function testShowsFormForStaffWhoCanEditContributions() {
    $this->logInAsOtherContact();
    $this->setPermissions(['access CiviCRM', 'view all contacts', 'edit contributions']);

    $form = $this->buildForm(['contribution_id' => $this->contribution['id']]);

    $this->assertTrue($form->elementExists('bank_account_number'));
  }

  /**
   * Test the form is refused for checksums that do not match the contact.
   *
   * @dataProvider invalidChecksumProvider
   */
  public function testRefusesInvalidChecksum($useOtherContact) {
    $checksum = 'abc_123_inf';
    if ($useOtherContact) {
      $otherContact = ContactFabricator::fabricate();
      $checksum = CRM_Contact_BAO_Contact_Utils::generateChecksum($otherContact['id']);
    }

    $form = $this->buildForm([
      'contribution_id' => $this->contribution['id'],
      'cs' => $checksum,
    ]);

    $this->assertFormRefused($form);
  }

  /**
   * Test the form is refused to logged-in users who are not the contact.
   */
  public function testRefusesOtherLoggedInUser() {
    $this->logInAsOtherContact();

    $form = $this->buildForm(['contribution_id' => $this->contribution['id']]);

    $this->assertFormRefused($form);
  }

  /**
   * Test the form is refused to staff who cannot edit contributions.
   */
  public function testRefusesStaffWithoutEditContributions() {
    $this->logInAsOtherContact();
    $this->setPermissions(['access CiviCRM', 'view all contacts']);

    $form = $this->buildForm(['contribution_id' => $this->contribution['id']]);

    $this->assertFormRefused($form);
  }

  /**
   * Test the mandate is saved for the contribution's contact.
   *
   * A contact_id in the submitted values is ignored.
   */
  public function testSavesMandateForContributionContactNotSubmittedContact() {
    SettingFabricator::fabricate();
    OriginatorNumberFabricator::fabricate();
    $otherContact = ContactFabricator::fabricate();
    $request = [
      'contribution_id' => $this->contribution['id'],
      'cs' => CRM_Contact_BAO_Contact_Utils::generateChecksum($this->contact['id']),
    ];
    $form = $this->buildForm($request);
    $form->_submitValues = $request + [
      'contact_id' => $otherContact['id'],
      'bank_name' => 'Test Bank',
      'bank_account_holder' => 'Test Holder',
      'bank_account_number' => '12345678',
      'bank_sort_code' => '12-34-56',
    ];

    try {
      $form->postProcess();
    }
    catch (CRM_Core_Exception_PrematureExitException $e) {
      // postProcess() ends by redirecting to the confirmation page.
    }

    $this->assertEquals(1, $this->countMandates($this->contact['id']));
    $this->assertEquals(0, $this->countMandates($otherContact['id']));
  }

  /**
   * Checksums that must not open the form.
   *
   * @return array
   */
  public function invalidChecksumProvider() {
    return [
      'malformed checksum' => [FALSE],
      'checksum of another contact' => [TRUE],
    ];
  }

  /**
   * Builds the setup form for the given request.
   *
   * @param array $request
   *
   * @return \CRM_ManualDirectDebit_Form_SetUp
   */
  private function buildForm(array $request) {
    $_GET = $_REQUEST = $request;
    $_POST = [];

    $form = new CRM_ManualDirectDebit_Form_SetUp();
    $form->controller = new CRM_Core_Controller_Simple('CRM_ManualDirectDebit_Form_SetUp', 'Set up your Direct Debit');
    $form->preProcess();
    $form->buildQuickForm();

    return $form;
  }

  /**
   * Asserts the form shows the error message instead of the bank fields.
   *
   * @param \CRM_ManualDirectDebit_Form_SetUp $form
   */
  private function assertFormRefused(CRM_ManualDirectDebit_Form_SetUp $form) {
    $this->assertFalse($form->elementExists('bank_account_number'));
    $errorMessage = (string) CRM_Core_Smarty::singleton()->getTemplateVars('errorMessage');
    $this->assertNotFalse(strpos($errorMessage, 'not valid for your account'), $errorMessage);
  }

  /**
   * Logs in as a contact other than the contribution's contact.
   */
  private function logInAsOtherContact() {
    $otherContact = ContactFabricator::fabricate();
    CRM_Core_Session::singleton()->set('userID', $otherContact['id']);
  }

  /**
   * Counts the mandates saved for a contact.
   *
   * @param int $contactId
   *
   * @return int
   */
  private function countMandates($contactId) {
    return (int) CRM_Core_DAO::singleValueQuery(
      'SELECT COUNT(*) FROM ' . CRM_ManualDirectDebit_Common_MandateStorageManager::DIRECT_DEBIT_TABLE_NAME . ' WHERE entity_id = %1',
      [1 => [$contactId, 'Integer']]
    );
  }

  /**
   * Sets the current user's permissions.
   *
   * @param array $permissions
   */
  private function setPermissions(array $permissions) {
    CRM_Core_Config::singleton()->userPermissionClass->permissions = $permissions;
  }

}
