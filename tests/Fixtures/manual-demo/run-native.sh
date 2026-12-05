#!/bin/sh
set -eu
export BILLING_WORKFLOW_REQUIRED=0 # Legacy fixture repair checks; board HTTP acceptance verifies the default-on workflow.
php -d memory_limit=128M /demo/seed-fixture.php
php -d memory_limit=128M /demo/print-pdf-maintenance.php prepare
php -d memory_limit=128M /demo/print-pdf-maintenance.php commit
pdftotext /app/storage/app/cap-management/beneficiary_payment_list_1_202611.pdf /tmp/payment-list.txt
php -d memory_limit=128M /demo/check-fixture.php
php -d memory_limit=128M /demo/guardian-print-check.php
for print_mode in performance child document; do
  pdftotext -layout "/tmp/guardian-$print_mode.pdf" "/tmp/guardian-$print_mode.txt"
done
php /demo/guardian-print-text-check.php
php -d memory_limit=128M /demo/print-pdf-maintenance.php undo
php -d memory_limit=128M /demo/check-fixture.php restored

php -d memory_limit=128M /demo/check-fixture.php billing-legacy
php -d memory_limit=128M /app/tools/demo-review/billing-time-maintenance.php prepare
php -d memory_limit=128M /app/tools/demo-review/billing-time-maintenance.php commit
php -d memory_limit=128M /app/tools/demo-review/billing-time-maintenance.php check
php -d memory_limit=128M /app/tools/demo-review/billing-time-maintenance.php undo
php -d memory_limit=128M /demo/check-fixture.php billing-restored

php -d memory_limit=128M /demo/check-fixture.php workflow-legacy
php -d memory_limit=128M /app/tools/demo-review/billing-workflow-maintenance.php prepare
php -d memory_limit=128M /app/tools/demo-review/billing-workflow-maintenance.php commit
php -d memory_limit=128M /app/tools/demo-review/billing-workflow-maintenance.php check
php -d memory_limit=128M /app/tools/demo-review/billing-workflow-maintenance.php undo
php -d memory_limit=128M /demo/check-fixture.php workflow-restored

php -d memory_limit=128M /demo/check-fixture.php board-legacy
php -d memory_limit=128M /app/tools/demo-review/billing-board-maintenance.php prepare
php -d memory_limit=128M /app/tools/demo-review/billing-board-maintenance.php commit
php -d memory_limit=128M /app/tools/demo-review/billing-board-maintenance.php check
php -d memory_limit=128M /demo/check-fixture.php board-active
php -d memory_limit=128M /app/tools/demo-review/billing-board-maintenance.php undo
php -d memory_limit=128M /demo/check-fixture.php board-restored

# Test the checklist-column update against the actual prior phase-6 schema, then restore the exact original bytes.
php -d memory_limit=128M /demo/tutorial-legacy.php
php -d memory_limit=128M /app/tools/demo-review/billing-tutorial-maintenance.php prepare
php -d memory_limit=128M /app/tools/demo-review/billing-tutorial-maintenance.php commit
php -d memory_limit=128M /app/tools/demo-review/billing-tutorial-maintenance.php check
php -d memory_limit=128M /app/tools/demo-review/billing-tutorial-maintenance.php undo
php -d memory_limit=128M /demo/tutorial-legacy.php restored
php -d memory_limit=256M /demo/tutorial-legacy.php reset-check
