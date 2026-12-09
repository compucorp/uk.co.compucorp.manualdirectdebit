<?php

use CRM_ManualDirectDebit_Test_Fabricator_Contact as ContactFabricator;
use CRM_ManualDirectDebit_Test_Fabricator_Mandate as MandateFabricator;

require_once __DIR__ . '/../../../../BaseHeadlessTest.php';

/**
 * Tests the mandate selection added to the payment form.
 *
 * @group headless
 */
class CRM_ManualDirectDebit_Hook_BuildForm_PaymentTest extends BaseHeadlessTest {

  /**
   * Account number of the fabricated mandate.
   *
   * @var string
   */
  const ACCOUNT_NUMBER = '87654321';

  /**
   * Contact the mandate belongs to.
   *
   * @var array
   */
  private $contact;

  /**
   * Request superglobals saved before each test.
   *
   * @var array
   */
  private $originalRequest;

  public function setUp(): void {
    parent::setUp();
    $this->originalRequest = [$_GET, $_REQUEST];
    $this->contact = ContactFabricator::fabricate();
    MandateFabricator::fabricate([
      'entity_id' => $this->contact['id'],
      'ac_number' => self::ACCOUNT_NUMBER,
    ]);
  }

  public function tearDown(): void {
    [$_GET, $_REQUEST] = $this->originalRequest;
    CRM_Core_Session::singleton()->set('userID', NULL);
    parent::tearDown();
  }

  /**
   * Test mandates are listed for staff who can record payments.
   *
   * @dataProvider recordPaymentPermissionProvider
   */
  public function testListsMandatesForStaffWhoCanRecordPayments($permission) {
    $this->setPermissions(['access CiviCRM', 'view all contacts', $permission]);

    $form = $this->buildPaymentForm(['cid' => $this->contact['id']]);

    $this->assertTrue($this->isAccountNumberListed($form));
  }

  /**
   * Test mandates are not listed for anonymous visitors.
   */
  public function testDoesNotListMandatesForAnonymousVisitor() {
    $this->setPermissions([]);

    $form = $this->buildPaymentForm(['cid' => $this->contact['id']]);

    $this->assertFalse($form->elementExists('mandate_id'));
  }

  /**
   * Test mandates are not listed for staff who cannot record payments.
   */
  public function testDoesNotListMandatesWithoutRecordPaymentPermission() {
    $this->setPermissions(['access CiviCRM', 'view all contacts']);

    $form = $this->buildPaymentForm(['cid' => $this->contact['id']]);

    $this->assertFalse($form->elementExists('mandate_id'));
  }

  /**
   * Test mandates are not listed for staff who cannot view the contact.
   */
  public function testDoesNotListMandatesWithoutContactAccess() {
    $this->setPermissions(['access CiviCRM', 'edit contributions']);

    $form = $this->buildPaymentForm(['cid' => $this->contact['id']]);

    $this->assertFalse($form->elementExists('mandate_id'));
  }

  /**
   * Test the contact sees their own mandates when logged in.
   */
  public function testListsMandatesForTheLoggedInContact() {
    $this->setPermissions([]);
    CRM_Core_Session::singleton()->set('userID', $this->contact['id']);

    $form = $this->buildPaymentForm(['cid' => $this->contact['id']]);

    $this->assertTrue($this->isAccountNumberListed($form));
  }

  /**
   * Test a logged-in contact does not see another contact's mandates.
   */
  public function testDoesNotListMandatesForAnotherLoggedInContact() {
    $this->setPermissions([]);
    $otherContact = ContactFabricator::fabricate();
    CRM_Core_Session::singleton()->set('userID', $otherContact['id']);

    $form = $this->buildPaymentForm(['cid' => $this->contact['id']]);

    $this->assertFalse($form->elementExists('mandate_id'));
  }

  /**
   * Test the contact sees their own mandates with a valid checksum.
   */
  public function testListsMandatesWithValidChecksum() {
    $this->setPermissions([]);

    $form = $this->buildPaymentForm([
      'cid' => $this->contact['id'],
      'cs' => CRM_Contact_BAO_Contact_Utils::generateChecksum($this->contact['id']),
    ]);

    $this->assertTrue($this->isAccountNumberListed($form));
  }

  /**
   * Test a checksum for another contact does not list the mandates.
   */
  public function testDoesNotListMandatesWithChecksumOfAnotherContact() {
    $this->setPermissions([]);
    $otherContact = ContactFabricator::fabricate();

    $form = $this->buildPaymentForm([
      'cid' => $this->contact['id'],
      'cs' => CRM_Contact_BAO_Contact_Utils::generateChecksum($otherContact['id']),
    ]);

    $this->assertFalse($form->elementExists('mandate_id'));
  }

  /**
   * Permissions that let staff record payments on back-office forms.
   *
   * @return array
   */
  public function recordPaymentPermissionProvider() {
    return [
      'edit contributions' => ['edit contributions'],
      'edit memberships' => ['edit memberships'],
      'edit event participants' => ['edit event participants'],
    ];
  }

  /**
   * Builds the payment form with Direct Debit chosen as payment method.
   *
   * @param array $request
   *
   * @return \CRM_Financial_Form_Payment
   */
  private function buildPaymentForm(array $request) {
    $_GET = $_REQUEST = $request;

    $form = new CRM_Financial_Form_Payment();
    $paymentInstrumentID = CRM_Core_PseudoConstant::getKey(
      'CRM_Contribute_BAO_Contribution',
      'payment_instrument_id',
      'direct_debit'
    );
    $this->assertNotEmpty($paymentInstrumentID, "The 'direct_debit' payment instrument is missing from the test database.");
    $form->paymentInstrumentID = (int) $paymentInstrumentID;
    $form->_formName = 'Contribution';
    $form->assign('paymentFields', []);
    $form->assign('requiredPaymentFields', []);

    (new CRM_ManualDirectDebit_Hook_BuildForm_Payment($form))->buildForm();

    return $form;
  }

  /**
   * Whether the mandate options include the fabricated account number.
   *
   * @param \CRM_Financial_Form_Payment $form
   *
   * @return bool
   */
  private function isAccountNumberListed(CRM_Financial_Form_Payment $form) {
    if (!$form->elementExists('mandate_id')) {
      return FALSE;
    }

    foreach ($form->getElement('mandate_id')->_options as $option) {
      if (strpos($option['text'], self::ACCOUNT_NUMBER) !== FALSE) {
        return TRUE;
      }
    }

    return FALSE;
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
