# Acumatica go-live troubleshooting

Hard-won notes from taking a real e‑commerce ↔ Acumatica (XRP) integration live over the
contract-based REST API. **Almost every blocker below is ERP *configuration*, not client
code** — and each one is invisible until you surface the real error body.

## Rule 0 — surface the real error first

Acumatica's HTTP status line is useless on its own (`failed with HTTP 422` / `HTTP 500
Operation failed`). The actual cause is in the **response body**, in places the top-level
`message` never shows:

- **422 validation:** a per-field `error` property hanging off the offending field
  (`{"CustomerClass":{"value":"X","error":"… cannot be found …"}}`), or `modelState`.
- **500 server error:** a **nested `innerException.exceptionMessage`** — the outer one is
  just `"Operation failed."`.

`AcumaticaException::summarize($responseBody)` (in this package) walks all of these and
returns one diagnosable line. Fold it into whatever you log:

```php
try {
    $acu->createSalesOrder($payload);
} catch (\Megzo\Acumatica\Exceptions\AcumaticaException $e) {
    // $e->getMessage() now already includes the distilled reason; the raw body is on $e->responseBody
    log_message('error', $e->getMessage());
}
```

If the body is *still* opaque (some 500s strip the inner exception), enable Acumatica's
**Request Profiler / Trace** (`SM205070`): tick *Log exceptions*, reproduce the call, then
open the exception detail. That always has the real .NET message.

---

## Known causes & fixes

### `GET StockItem` → HTTP 404
**Cause:** you're hitting a **custom published endpoint**, not the standard `Default` one.
Custom endpoints expose different entity names (e.g. `StockProduct` / `SalesOrders` /
`Customers`, with prices/availability split into `Prices` + `StockInfo`).
**Fix:** point the client's entity names + `endpoint_name`/`version` at the published
contract. Confirm the exact entity & field names with the Acumatica admin (or the endpoint's
Swagger). See the CodeIgniter example for a worked custom-endpoint client.

### `Customer Class 'X' cannot be found in the system`
**Cause:** you're sending a customer class code that doesn't exist in *this* instance.
Migration *plans* often differ from what was actually loaded — don't assume a planned code
exists.
**Fix:** look up the real class codes (Customer Classes screen) and configure that exact
value. Default your code to an existing class, not a hopeful one.

### `PrepaymentAcctID: Account NNNN is not a control account. Please select an account configured as a control account for AR`
**Cause:** the customer class's AR / prepayment GL account isn't flagged as an **AR control
account**, so Acumatica refuses to attach it to a customer. (You don't send this field — it's
defaulted from the class.)
**Fix:** Chart of Accounts → that account → set *Control Account Module = Accounts Receivable*.
Or point the class's prepayment account at one already configured as AR control.

### Whole order fails on a *customer* field (per-customer strategy)
**Cause:** with a per-customer strategy you `PUT Customers` **before** `PUT SalesOrders`, so
*any* customer-payload field error fails the entire order — and the customer payload is usually
where the most unverified field names live.
**Fix to isolate:** temporarily switch to a **generic** strategy pointing at one customer code
that already exists, which removes the customer create from the order path and tests the order
header alone. Re-enable per-customer once the customer fields are confirmed.

### `SalesOrders` → HTTP 500 `Cannot generate the next number for the <X>ORDER sequence`
Two distinct root causes — check both:
1. **Numbering sequence missing / exhausted.** The order type references a numbering
   sequence that doesn't exist or has run out of its range.
   **Fix:** create it / extend its end number; ensure auto-numbering is on and not "manual".
2. **Order date outside the numbering range's valid window.** Document numbering uses the
   **document date**. If the order's `Date` is before the numbering range's start date, there's
   no valid range for it → this exact error, even though current-dated orders work fine.
   **Fix:** extend the numbering range's start date back to cover historical dates, **or** don't
   push the order's historical date (post with the current business date), **or** only push
   orders dated within the open window.

### Product push (`StockItem` / `StockProduct` create) returns 422 on every item
**Cause:** many thin custom endpoints can't *create* inventory items (no `ItemClass` / price
field on the entity). The catalogue is mastered in Acumatica and flows shop-ward, not the
reverse.
**Fix:** make outbound product push **opt-in / off by default** so it can't flood the queue
with rejections. Link products by an existing key (EAN / barcode) instead.

---

## Debugging order of operations

1. Make errors diagnosable (`summarize()` into your logs / an admin panel).
2. Push **one** order and read the **named field** in the error.
3. Fix that one thing (almost always ERP-side), repeat. Each push surfaces the next missing
   object in a partially-configured instance.
4. Before any bulk send: set a go-live **date cutoff** so historical orders aren't pushed
   (they'd duplicate the migration's opening balances), and clear any stale queue backlog.
