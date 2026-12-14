<?php

use CRM_ManualDirectDebit_Common_MessageTemplate as MessageTemplate;
use CRM_ManualDirectDebit_Test_Fabricator_Contact as ContactFabricator;
use CRM_ManualDirectDebit_Test_Fabricator_Mandate as MandateFabricator;
use CRM_ManualDirectDebit_Test_Fabricator_Setting as SettingFabricator;
use CRM_MembershipExtras_Test_Fabricator_MembershipType as MembershipTypeFabricator;

require_once __DIR__ . '/../../../BaseHeadlessTest.php';

/**
 * Runs tests on the "Print Direct Debit Letters" membership task.
 *
 * @group headless
 */
class CRM_ManualDirectDebit_Form_PrintMergeDocumentTest extends BaseHeadlessTest {

  use CRM_ManualDirectDebit_Test_Helper_PaymentPlanTrait;

  /**
   * The task being tested.
   *
   * @var CRM_ManualDirectDebit_Form_PrintMergeDocument
   */
  private $form;

  /**
   * Writes mandates and their links to contributions.
   *
   * @var CRM_ManualDirectDebit_Common_MandateStorageManager
   */
  private $mandateStorage;

  /**
   * Sets up the task and the Direct Debit settings mandates need.
   */
  public function setUp(): void {
    SettingFabricator::fabricate();
    $this->mandateStorage = new CRM_ManualDirectDebit_Common_MandateStorageManager();
    $this->form = new CRM_ManualDirectDebit_Form_PrintMergeDocument();
  }

  /**
   * Tests every Direct Debit template the extension installs renders.
   *
   * The letters are generated from the templates shipped with the extension,
   * so this is the check that matters: each one must come out with its Direct
   * Debit content resolved, and with no Smarty markup left behind.
   */
  public function testInstalledDirectDebitTemplatesRender() {
    $membershipId = $this->setUpDirectDebitMembership();

    foreach (MessageTemplate::getDefaultDirectDebitTemplates() as $template) {
      $html = $this->generateLetter($membershipId, $this->getInstalledTemplateBody($template['name']));

      $this->assertNotEmpty($html, 'No letter was generated for ' . $template['name']);
      $this->assertStringContainsString('Lloyds Bank', $html, 'Mandate details are missing from ' . $template['name']);
      $this->assertStringContainsString('debit.png', $html, 'The Direct Debit logo is missing from ' . $template['name']);
      $this->assertStringContainsString('The Direct Debit Guarantee', $html, 'The guarantee is missing from ' . $template['name']);
      $this->assertUnresolvedMarkupIsAbsent($html, $template['name']);
    }
  }

  /**
   * Tests the template parameters and the contact tokens both resolve.
   *
   * Direct Debit templates mix Smarty variables collected per membership with
   * ordinary CiviCRM tokens, and both have to survive the same render.
   */
  public function testTemplateParamsAndTokensAreResolved() {
    $membershipId = $this->setUpDirectDebitMembership();
    $contactId = civicrm_api3('Membership', 'getvalue', [
      'id' => $membershipId,
      'return' => 'contact_id',
    ]);
    $displayName = civicrm_api3('Contact', 'getvalue', [
      'id' => $contactId,
      'return' => 'display_name',
    ]);

    $body = '<p>{contact.display_name}</p>'
      . '<p>{$mandateData.bank_name} / {$mandateData.account_holder_name}</p>'
      . '<img src="{$directDebitImageSrc}" />'
      . '<p>{ts}Thank you for choosing Direct Debit.{/ts}</p>';

    $html = $this->generateLetter($membershipId, $body);

    $this->assertStringContainsString($displayName, $html, 'The contact token was not resolved');
    $this->assertStringContainsString('Lloyds Bank', $html, 'The mandate template parameter was not resolved');
    $this->assertStringContainsString('John Doe', $html, 'The account holder template parameter was not resolved');
    $this->assertStringContainsString('debit.png', $html, 'The Direct Debit logo was not resolved');
    $this->assertStringContainsString('Thank you for choosing Direct Debit.', $html, 'The translated string was not rendered');
    $this->assertUnresolvedMarkupIsAbsent($html, 'the test template');
  }

  /**
   * Tests a membership with nothing to bill is reported rather than fatal.
   *
   * The task collects these and logs them once the rest of the letters have
   * been generated, so the exception has to reach it intact.
   */
  public function testMembershipWithoutAContributionIsRejected() {
    $membershipId = $this->createMembershipWithoutAContribution();

    // Asserted on the message rather than the class: the collector throws
    // CRM_Core_Exception here and CiviCRM_API3_Exception on the 6.8.x line.
    $this->expectException(Exception::class);
    $this->expectExceptionMessage("Can't find contribution id by membership id");

    $this->generateLetter($membershipId, '<p>{$mandateData.bank_name}</p>');
  }

  /**
   * Tests the contact lookup that decides who a letter is recorded against.
   *
   * Activities are recorded per contact, so a contact holding more than one
   * membership has to resolve to a single contact ID, and a membership that
   * was not asked for must not appear at all.
   */
  public function testContactLookupResolvesEachMembershipToItsContact() {
    $firstMembershipId = $this->setUpDirectDebitMembership();
    $contactId = civicrm_api3('Membership', 'getvalue', [
      'id' => $firstMembershipId,
      'return' => 'contact_id',
    ]);
    $secondMembershipId = $this->addMembershipToContact($contactId);
    $otherMembershipId = $this->createMembershipWithoutAContribution();

    $contactIds = $this->getContactIdsKeyedByMembership([$firstMembershipId, $secondMembershipId]);

    $this->assertEquals(
      [$firstMembershipId => $contactId, $secondMembershipId => $contactId],
      $contactIds,
      'Both memberships should resolve to the one contact that holds them'
    );
    $this->assertCount(1, array_unique($contactIds), 'The contact should collapse to a single activity recipient');
    $this->assertArrayNotHasKey($otherMembershipId, $contactIds, 'Only the requested memberships should be returned');
  }

  /**
   * Tests a membership with no contact is skipped, not recorded as written to.
   *
   * A membership selected in the search can be gone by the time the form is
   * submitted. Its contact used to come back as NULL and be carried through:
   * PHP keys an array by NULL as the empty string, so the run ended up asking
   * for an activity against contact '', which failed outside the per-membership
   * try/catch and took the whole run down with it.
   */
  public function testMembershipWithoutAContactIsSkipped() {
    $membershipId = $this->setUpDirectDebitMembership();
    $missingMembershipId = $this->deletedMembershipId();

    $generated = $this->collectLetters([$membershipId, $missingMembershipId]);

    $this->assertCount(1, $generated['letters'], 'Only the membership with a contact should produce a letter');
    $this->assertEquals(
      [$this->contactIdOf($membershipId)],
      $generated['contactIds'],
      'The membership with no contact should not be recorded against anyone'
    );
    $this->assertNotContainsEquals('', $generated['contactIds'], 'An empty contact ID must never reach createActivities()');
    $this->assertArrayHasKey($missingMembershipId, $generated['failed']);
    $this->assertStringContainsString('could not be matched to a contact', $generated['failed'][$missingMembershipId]);
  }

  /**
   * Tests a contact holding several memberships is recorded once.
   *
   * Letter activities are recorded per contact, so a contact who is sent two
   * letters must still only be written down once.
   */
  public function testAContactWithSeveralMembershipsIsRecordedOnce() {
    $firstMembershipId = $this->setUpDirectDebitMembership();
    $contactId = $this->contactIdOf($firstMembershipId);

    // Billed by the same contribution, which is what a membership order with
    // two line items looks like, so both memberships have something to render.
    $secondMembershipId = $this->addMembershipToContact($contactId);
    civicrm_api3('MembershipPayment', 'create', [
      'membership_id' => $secondMembershipId,
      'contribution_id' => $this->getContributionIdFor($firstMembershipId),
    ]);

    $generated = $this->collectLetters([$firstMembershipId, $secondMembershipId]);

    $this->assertCount(2, $generated['letters'], 'Both memberships should produce a letter');
    $this->assertEquals([$contactId], $generated['contactIds'], 'The contact should be recorded exactly once');
    $this->assertEmpty($generated['failed'], 'Neither membership should have failed');
  }

  /**
   * Tests one membership with nothing to bill does not stop the others.
   *
   * This is the behaviour the task was written for: the rest of the letters
   * are still produced, and the member who did not get one is not recorded as
   * having been written to.
   */
  public function testAMembershipWithNothingToBillDoesNotStopTheRest() {
    $membershipId = $this->setUpDirectDebitMembership();
    $unbillableMembershipId = $this->createMembershipWithoutAContribution();

    $generated = $this->collectLetters([$membershipId, $unbillableMembershipId]);

    $this->assertCount(1, $generated['letters'], 'The membership that could be billed should still produce a letter');
    $this->assertEquals(
      [$this->contactIdOf($membershipId)],
      $generated['contactIds'],
      'Nothing should be recorded against the member who got no letter'
    );
    $this->assertArrayHasKey($unbillableMembershipId, $generated['failed']);
    $this->assertStringContainsString(
      "Can't find contribution id by membership id",
      $generated['failed'][$unbillableMembershipId],
      'The reason the membership failed should be carried through to the log'
    );
  }

  /**
   * Gives an existing contact a second membership.
   *
   * @param int $contactId
   *   Contact to add the membership to.
   *
   * @return int
   *   ID of the created membership.
   */
  private function addMembershipToContact($contactId) {
    $membershipType = MembershipTypeFabricator::fabricate([
      'name' => 'Test Second Membership',
      'period_type' => 'rolling',
      'minimum_fee' => 60,
      'duration_interval' => 1,
      'duration_unit' => 'year',
    ]);

    return civicrm_api3('Membership', 'create', [
      'contact_id' => $contactId,
      'membership_type_id' => $membershipType['id'],
      'join_date' => '2026-01-01',
      'start_date' => '2026-01-01',
    ])['id'];
  }

  /**
   * Runs the form's letter collection over the given memberships.
   *
   * @param array $membershipIds
   *   Memberships to generate letters for.
   *
   * @return array
   *   The letters, the contacts to record them against, and the failures.
   */
  private function collectLetters($membershipIds) {
    $method = new ReflectionMethod($this->form, 'generateDirectDebitLetters');
    $method->setAccessible(TRUE);

    return $method->invoke($this->form, $membershipIds, '<p>{$mandateData.bank_name}</p>');
  }

  /**
   * Creates a membership and deletes it, leaving an ID nothing answers to.
   *
   * @return int
   *   ID of the deleted membership.
   */
  private function deletedMembershipId() {
    $membershipId = $this->createMembershipWithoutAContribution();
    civicrm_api3('Membership', 'delete', ['id' => $membershipId]);

    return $membershipId;
  }

  /**
   * Returns the contact a membership belongs to.
   *
   * @param int $membershipId
   *   The membership to look up.
   *
   * @return int
   *   ID of the contact.
   */
  private function contactIdOf($membershipId) {
    return (int) civicrm_api3('Membership', 'getvalue', [
      'id' => $membershipId,
      'return' => 'contact_id',
    ]);
  }

  /**
   * Returns the contribution a membership is billed by.
   *
   * The same one the data collector reads, so a membership this finds a
   * contribution for is a membership a letter can be generated for.
   *
   * @param int $membershipId
   *   The membership to look up.
   *
   * @return int
   *   ID of the contribution.
   */
  private function getContributionIdFor($membershipId) {
    return (int) civicrm_api3('MembershipPayment', 'getvalue', [
      'membership_id' => $membershipId,
      'return' => 'contribution_id',
      'options' => ['sort' => 'contribution_id DESC', 'limit' => 1],
    ]);
  }

  /**
   * Generates a single Direct Debit letter.
   *
   * @param int $membershipId
   *   Membership to generate the letter for.
   * @param string $body
   *   Body of the message template to render.
   *
   * @return string
   *   The rendered letter.
   */
  private function generateLetter($membershipId, $body) {
    $method = new ReflectionMethod($this->form, 'generateDirectDebitHTML');
    $method->setAccessible(TRUE);

    $contactIds = $this->getContactIdsKeyedByMembership([$membershipId]);

    return $method->invoke($this->form, $membershipId, $contactIds[$membershipId], $body);
  }

  /**
   * Calls the form's membership to contact lookup.
   *
   * @param array $membershipIds
   *   Memberships to look up.
   *
   * @return array
   *   Contact ID, keyed by membership ID.
   */
  private function getContactIdsKeyedByMembership($membershipIds) {
    $method = new ReflectionMethod($this->form, 'getContactIdsKeyedByMembership');
    $method->setAccessible(TRUE);

    return $method->invoke($this->form, $membershipIds);
  }

  /**
   * Creates a Direct Debit payment plan membership with a mandate.
   *
   * @return int
   *   ID of the created membership.
   */
  private function setUpDirectDebitMembership() {
    $recurringContribution = $this->setupPlan('2026-01-01', '2026-01-01');
    $membershipId = $recurringContribution['membership_id'];

    $contributionId = $this->getContributionIdFor($membershipId);

    $mandate = MandateFabricator::fabricate(['entity_id' => $recurringContribution['contact_id']]);
    $this->mandateStorage->assignRecurringContributionMandate($recurringContribution['id'], $mandate['id']);
    $this->mandateStorage->assignContributionMandate($contributionId, $mandate['id']);

    return $membershipId;
  }

  /**
   * Creates a membership that has no contribution attached to it.
   *
   * @return int
   *   ID of the created membership.
   */
  private function createMembershipWithoutAContribution() {
    $contact = ContactFabricator::fabricate();
    $membershipType = MembershipTypeFabricator::fabricate([
      'name' => 'Test Membership Without Payment',
      'period_type' => 'rolling',
      'minimum_fee' => 120,
      'duration_interval' => 1,
      'duration_unit' => 'year',
    ]);

    return civicrm_api3('Membership', 'create', [
      'contact_id' => $contact['id'],
      'membership_type_id' => $membershipType['id'],
      'join_date' => '2026-01-01',
      'start_date' => '2026-01-01',
    ])['id'];
  }

  /**
   * Reads the body of one of the installed Direct Debit templates.
   *
   * @param string $templateName
   *   Machine name of the Direct Debit template.
   *
   * @return string
   *   Body of the message template.
   */
  private function getInstalledTemplateBody($templateName) {
    $templateId = MessageTemplate::getTemplateIdByName($templateName);
    $this->assertNotEmpty($templateId, 'The ' . $templateName . ' template was not installed');

    return civicrm_api3('MessageTemplate', 'getvalue', [
      'id' => $templateId,
      'return' => 'msg_html',
    ]);
  }

  /**
   * Asserts a rendered letter has no Smarty markup left in it.
   *
   * @param string $html
   *   The rendered letter.
   * @param string $templateName
   *   Name of the template, used in the failure message.
   */
  private function assertUnresolvedMarkupIsAbsent($html, $templateName) {
    foreach (['{$', '{ts}', '{if ', '{foreach '] as $markup) {
      $this->assertStringNotContainsString($markup, $html, 'Unresolved "' . $markup . '" left in ' . $templateName);
    }
  }

}
