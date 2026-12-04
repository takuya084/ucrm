<?php
namespace App\Exceptions;

use App\Services\Billing\IssueCatalog;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Validator;

/** Keeps machine diagnosis outside the human validation message. */
final class BillingIssueException extends ValidationException
{
 public readonly string $reason;
 public function __construct(public readonly string $issueCode,public readonly array $issueValues=[],string $field='billing') {
  $this->reason=$issueCode==='planned_support_missing'?'planned_time_missing':(($issueCode!=='extension_code_unresolved'&&str_starts_with($issueCode,'extension_'))||in_array($issueCode,['actual_time_invalid','shortening_reason_invalid','shortening_reason_missing','support_outside_attendance','support_shortening_missing','facility_shortening_time_missing','support_minimum_unmet','school_day_time_unknown'],true)?'billing_time_unconfirmed':$issueCode);
  $validator=Validator::make([],[]);
  $validator->errors()->add($field,IssueCatalog::message($issueCode,$issueValues));
  parent::__construct($validator);
 }
}
