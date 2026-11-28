# Merchant delivery visibility

The recovery detail sidebar includes a read-only WhatsApp delivery card. It
uses the existing WordPress administrator REST authorization and connected
installation credentials, never a browser-supplied shop identity.

- WordPress GET `/moda-interact/v1/merchant/recoveries/{recoveryId}/delivery`
  proxies API GET `/v1/merchant/recoveries/{recoveryId}/delivery` (delivery v1).
- The proxy strips WordPress's supported `_locale=user` parameter and rejects
  all other query parameters and request bodies. It checks local connection
  identity before and after the hosted read and returns private, no-store data.
- PHP and browser validators enforce the same bounded delivery projection:
  at most 100 physical attempts across initial and follow-up slots, exact DTO
  fields, recovery ID matching, stable enumerated statuses, timestamp and
  lineage consistency, and compensation evidence. Unrecognised or malformed
  responses fail closed; existing summary, conversation and related reads
  remain independently available.
- Recorded reconsideration dates are lower bounds, not guaranteed send times.
  Additional attempts recorded includes prepared attempts; remaining budget
  is not a promise of funding or eligibility. Historical credit compensation
  is not the current available credit balance.
- The only new UI action is Refresh. It performs a GET and cannot schedule,
  release or execute a retry. Background and platform Admin retain retry
  responsibility. Conflicting history is not rendered as confirmed delivery
  or compensation.

The API deployment must already include the 5d.1 delivery endpoint. The
WordPress plugin needs no new migration or credential. Earlier API deployments
without the endpoint display an isolated unavailable state in this card.

Translations use the existing gettext POT and 19 PO inputs, with English
source for the twentieth locale. `npm run i18n:verify:20` regenerates the
38 ignored runtime assets; production packaging also generates them.

Focused checks:

```sh
php vendor/bin/phpunit --filter RecoveryDetailControllerTest
node --test tests/integration/recovery-delivery-contract.test.mjs
npx vitest run tests/js/recovery-delivery.test.js tests/js/recovery-detail-integration.test.js tests/js/recovery-detail-shell.test.js tests/js/recovery-detail-shopify-visual-parity.test.js
npm run i18n:verify:20
npm run test:i18n
npm run build
```
