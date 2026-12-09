<?php

use CRM_ManualDirectDebit_ExtensionUtil as E;

/**
 * Form Manual Direct Debit Setup up Form
 *
 */
class CRM_ManualDirectDebit_Form_SetUp extends CRM_Core_Form {

  /**
   * @var int
   */
  private $contributionId;

  /**
   * The Pending, payment-plan contribution being set up, once validated.
   *
   * @var array
   */
  private $contribution = [];

  /**
   * Message shown instead of the form when it cannot be used.
   *
   * @var string|null
   */
  private $errorMessage;

  /**
   * @throws CRM_Core_Exception
   */
  public function preProcess() {
    parent::preProcess();
    $this->contributionId = CRM_Utils_Request::retrieveValue('contribution_id', 'Positive', NULL);
    if ($this->contributionId == NULL) {
      CRM_Utils_System::redirect('/');
    }
    CRM_Utils_System::setTitle(E::ts('Set up your Direct Debit'));

    $checksum = $this->getChecksum();
    if (empty($checksum) && !CRM_Core_Session::getLoggedInContactID()) {
      $this->redirectToLogin();
    }

    $contribution = $this->getContribution();
    if (empty($contribution) || !$this->canAccessContribution((int) $contribution['contact_id'], $checksum)) {
      $this->errorMessage = E::ts('This link is not valid for your account. Please contact the administrator for the correct link to set up a direct debit.');
    }
    elseif ($contribution['contribution_status_id'] != CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_Contribution', 'contribution_status_id', 'Pending')) {
      $this->errorMessage = E::ts('This invoice is already paid. Please contact the administrator for the correct link to setup direct debit.');
    }
    elseif (empty($contribution['contribution_recur_id'])) {
      $this->errorMessage = E::ts('This invoice is not part of a payment plan. Please contact the administrator for the correct link to set up a direct debit.');
    }
    else {
      $this->contribution = $contribution;
    }
  }

  /**
   * @throws CRM_Core_Exception
   */
  public function buildQuickForm() {
    parent::buildQuickForm();
    if ($this->errorMessage !== NULL) {
      $this->assign('errorMessage', $this->errorMessage);
      return;
    }

    $contribution = $this->contribution;
    $this->assign('invoiceNumber', $contribution['invoice_number']);
    $this->assign('amount', $this->calculateAmount($contribution['total_amount'], $contribution['tax_amount']));

    if (!empty($contribution['tax_amount']) && $contribution['tax_amount'] != '0.00') {
      $this->assign('taxAmount', $contribution['tax_amount']);
    }
    $this->assign('totalAmount', $contribution['total_amount']);

    $this->add('text', 'bank_name', E::ts('Bank name:'), ['size' => 40], TRUE);
    $this->add('text', 'bank_account_holder', E::ts('Name of Account holder:'), ['size' => 40], TRUE);
    $this->add('text', 'bank_account_number', E::ts('Account number:'), ['size' => 40], TRUE);
    $this->add('text', 'bank_sort_code', E::ts('Sort code:'), ['size' => 40], TRUE);
    $this->add('hidden', 'contribution_id', $this->contributionId);

    $this->addButtons([
      [
        'type' => 'submit',
        'name' => E::ts('Submit'),
        'isDefault' => TRUE,
      ],
    ]);

  }

  public function postProcess() {
    parent::postProcess();

    // The contribution and its contact come from the validated request, never
    // from the submitted values.
    if (empty($this->contribution)) {
      return;
    }

    $values = $this->exportValues();
    $contributionId = $this->contributionId;
    $this->updateContribution($contributionId);
    $recurringContribution = $this->getRecurringContribution($contributionId);
    $this->updateRecurringContribution($recurringContribution, $values);
    $mandate = $this->createDirectDebitMandate((int) $this->contribution['contact_id'], $values);
    $this->attachDirectDebitMandateToContributions(
      $mandate->id,
      $contributionId,
      $recurringContribution['id']
    );

    $url = CRM_Utils_System::url('civicrm/direct_debit/setup/confirmation');
    CRM_Utils_System::redirect($url);
  }

  /**
   * Checks the current user may set up direct debit for the contribution.
   *
   * Allowed for the contribution's contact, logged in or with a valid
   * checksum, and for staff who can edit contributions and view the contact.
   *
   * @param int $contactId
   * @param string|null $checksum
   *
   * @return bool
   */
  private function canAccessContribution(int $contactId, ?string $checksum): bool {
    $loggedInContactId = (int) CRM_Core_Session::getLoggedInContactID();
    if ($loggedInContactId > 0 && $loggedInContactId === $contactId) {
      return TRUE;
    }

    if (!empty($checksum) && CRM_Contact_BAO_Contact_Utils::validChecksum($contactId, $checksum)) {
      return TRUE;
    }

    return CRM_Core_Permission::check('edit contributions')
      && CRM_Contact_BAO_Contact_Permission::allow($contactId, CRM_Core_Permission::VIEW);
  }

  /**
   * Gets the checksum from the link, kept for the form's submission.
   *
   * @return string|null
   */
  private function getChecksum(): ?string {
    $checksum = CRM_Utils_Request::retrieve('cs', 'String', $this);

    return empty($checksum) ? NULL : (string) $checksum;
  }

  /**
   * Sends a logged-out visitor to log in, then back to this link.
   */
  private function redirectToLogin() {
    $path = 'civicrm/direct_debit/setup';
    $query = 'contribution_id=' . $this->contributionId;
    $userSystem = CRM_Core_Config::singleton()->userSystem;
    // Drupal and Backdrop take an internal path as the login destination and
    // ignore a full URL; the other CMSs take a full URL.
    $destination = $userSystem instanceof CRM_Utils_System_DrupalBase
      ? $path . '?' . $query
      : CRM_Utils_System::url($path, $query, TRUE, NULL, FALSE);
    CRM_Utils_System::redirect($userSystem->getLoginURL($destination));
  }

  /**
   * @param $contributionId
   * @return mixed
   * @throws CRM_Core_Exception
   */
  private function getRecurringContribution($contributionId) {
    return civicrm_api3('Contribution', 'getsingle', [
      'id' => $contributionId,
      'api.ContributionRecur.get' => [],
    ])['api.ContributionRecur.get']['values'][0];
  }

  /**
   * @param $recurringContribution
   * @param $values
   * @throws CRM_Core_Exception
   */
  private function updateRecurringContribution($recurringContribution) {
    $paymentDates = $this->getPaymentDates();
    $cycleDay = $this->getCycleDay($paymentDates, $recurringContribution['frequency_unit']);

    civicrm_api3('ContributionRecur', 'create', [
      'id' => $recurringContribution['id'],
      'payment_instrument_id' => 'direct_debit',
      'cycle_day' => $cycleDay,
    ]);

  }

  /**
   * @param $contributionId
   */
  private function updateContribution($contributionId) {
    civicrm_api3('Contribution', 'create', [
      'id' => $contributionId,
      'payment_instrument_id' => 'direct_debit',
    ]);
  }

  /**
   * @param int $contactId
   * @param array $values
   * @return CRM_Core_DAO|object
   * @throws CRM_Core_Exception
   */
  private function createDirectDebitMandate(int $contactId, $values) {
    $defaultDDCode = civicrm_api3('OptionValue', 'get', [
      'sequential' => 1,
      'option_group_id' => 'direct_debit_codes',
      'label' => "0N",
    ])['values'][0]['value'];

    //Get the first return value for originator number
    $originatorNumber = civicrm_api3('OptionValue', 'get', [
      'sequential' => 1,
      'option_group_id' => "direct_debit_originator_number",
      'weight' => 1,
    ])['values'][0]['value'];

    $now = new DateTime();
    $mandateValues = [
      'entity_id' => $contactId,
      'bank_name' => $values['bank_name'],
      'account_holder_name' => $values['bank_account_holder'],
      'ac_number' => $values['bank_account_number'],
      'sort_code' => $values['bank_sort_code'],
      'dd_code' => $defaultDDCode,
      'start_date' => $now->format('Y-m-d H:i:s'),
      'dd_ref' => 'DD Ref',
      'authorisation_date' => $now->format('Y-m-d H:i:s'),
      'originator_number' => $originatorNumber,
    ];

    $storageManager = new CRM_ManualDirectDebit_Common_MandateStorageManager();
    return $storageManager->saveDirectDebitMandate($contactId, $mandateValues);

  }

  /**
   * @param $mandateId
   * @param $contributionId
   * @param $recurringContributionId
   */
  private function attachDirectDebitMandateToContributions($mandateId, $contributionId, $recurringContributionId) {
    $storageManager = new CRM_ManualDirectDebit_Common_MandateStorageManager();
    $storageManager->assignRecurringContributionMandate($recurringContributionId, $mandateId);
    $storageManager->assignContributionMandate($contributionId, $mandateId);
  }

  /**
   * @param $paymentDates
   * @param $frequencyUnit
   * @return integer
   */
  private function getCycleDay($paymentDates, $frequencyUnit) {
    //Get the first payment collection run date set in the configuration
    $firstPaymentRunDate = $paymentDates['payment_collection_run_dates'][0];
    if ($frequencyUnit != 'year') {
      return $firstPaymentRunDate;
    }
    $minimumDaysToFirstPayment = $paymentDates['minimum_days_to_first_payment'];
    $now = new DateTime();
    $isPaymentRunDateInThePast = TRUE;
    $cycleDate = NULL;
    foreach ($paymentDates['payment_collection_run_dates'] as $paymentDay) {
      $cycleDate = DateTime::createFromFormat('Y-m-d', $now->format('Y-m' . '-' . $paymentDay));
      $dateDiff = date_diff($cycleDate, $now);
      if ($cycleDate < $now) {
        continue;
      }
      elseif ($dateDiff->format('%a') < $minimumDaysToFirstPayment) {
        continue;
      }
      else {
        //Returns false as we found the date that are not in the past.
        $isPaymentRunDateInThePast = FALSE;
        break;
      }
    }
    //If cycle date is in the past, set cycle date should be next month from the first date of payment run dates
    if ($isPaymentRunDateInThePast) {
      $cycleDate = DateTime::createFromFormat('Y-m-d', $now->format('Y-m' . '-' . $firstPaymentRunDate));
      $cycleDate = $cycleDate->modify('next month');
    }

    return (int) $cycleDate->format('z') + 1;
  }

  /**
   * @param $totalAmount
   * @param $taxAmount
   * @return mixed
   */
  private function calculateAmount($totalAmount, $taxAmount) {
    return $totalAmount - $taxAmount;
  }

  /**
   * @return array
   * @throws CRM_Core_Exception
   */
  private function getPaymentDates() {
    $settingsManager = new CRM_ManualDirectDebit_Common_SettingsManager();
    $settings = $settingsManager->getManualDirectDebitSettings();
    return [
      'payment_collection_run_dates' => $settings['payment_collection_run_dates'],
      'minimum_days_to_first_payment' => $settings['minimum_days_to_first_payment'],
    ];
  }

  /**
   * @return array|mixed
   * @throws CRM_Core_Exception
   */
  private function getContribution() {
    if (empty($this->contributionId)) {
      return [];
    }

    $contribution = civicrm_api3('Contribution', 'get', [
      'sequential' => 1,
      'id' => $this->contributionId,
      'return' => [
        'contact_id',
        'contribution_status_id',
        'contribution_recur_id',
        'invoice_number',
        'tax_amount',
        'total_amount',
      ],
    ]);

    if (empty($contribution['values'])) {
      return [];
    }

    return $contribution['values'][0];
  }

}
