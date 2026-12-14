<?php

/**
 * Permission checks for Direct Debit batch management.
 */
class CRM_ManualDirectDebit_Common_Permission {

  /**
   * Permissions that allow managing Direct Debit batches (any one is enough).
   */
  const MANAGE_BATCHES_PERMISSIONS = [
    'can manage direct debit batches',
    'administer ManualDirectDebit',
    'administer CiviCRM',
  ];

  /**
   * Checks whether the current user can manage Direct Debit batches.
   *
   * @return bool
   */
  public static function canManageBatches() {
    return CRM_Core_Permission::check([self::MANAGE_BATCHES_PERMISSIONS]);
  }

  /**
   * Ends the request with a 403 JSON response if the current user
   * cannot manage Direct Debit batches.
   */
  public static function assertCanManageBatchesForAjax() {
    if (self::canManageBatches()) {
      return;
    }

    // PHP 8.3 warns when output has already started, as it has under PHPUnit.
    if (!headers_sent()) {
      http_response_code(403);
    }
    CRM_Utils_JSON::output([
      'status' => ts('You do not have permission to manage Direct Debit batches.'),
      'is_error' => 1,
    ]);
  }

}
