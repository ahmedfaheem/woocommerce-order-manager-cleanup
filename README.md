# WooCommerce Order Manager & Cleanup

Install: zip the folder `woocommerce-order-manager-cleanup`, upload via Plugins → Add New, activate. Open **Tools → Order Manager & Cleanup**.

## Test checklist
1. Thousands of old orders: export runs in 200-order batches, delete in 25-order batches with a progress bar.
2. No old orders: both buttons disabled, "No old orders".
3. Change 3 → 6 months: the summary refreshes, and Delete locks again until you export that period.
4. Export: only reads data. Order counts are identical before and after.
5. Delete without export (or after changing the period): server returns "Deletion blocked".
6. Log in as Shop Manager or Editor: no menu entry, and `tools.php?page=womc-order-manager` and the AJAX calls return 403.
7. Call `admin-ajax.php?action=womc_delete_start` without a nonce or capability: 403.
8. Failures: orders whose `delete()` fails are counted, listed by ID in the report and the log, and skipped (never retried in a loop).
9. HPOS: WooCommerce → Settings → Advanced → Features. Test with HPOS on and off (with sync). Only `wc_get_orders()` and the CRUD API are used.

## Notes
- The cutoff is today 00:00 (WP timezone) minus N months. It is stable all day, which ties the export to the delete.
- CSV: UTF-8 BOM, one row per order item (order data repeats on each row). CommissionState is read from order meta `CommissionState` / `_CommissionState` / `commission_state`.
- Exports are stored in `uploads/womc-exports/` (direct access blocked). They are not purged automatically.
