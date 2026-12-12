# ATH Móvil Partner Split — proposal and sandbox

A proposed extension to the [ATH Móvil Payment Button API](https://github.com/evertec/ATHM-Payment-Button-API) that lets
an **integration partner** receive a fee on a payment with **one approval by the customer**, the way Stripe Connect,
Square and PayPal Commerce Platform already do. Includes a working sandbox.

| File | What it is |
|---|---|
| [PROPOSAL.md](PROPOSAL.md) | The proposal: the problem, what other processors do, what we propose, what Evertec gains |
| [openapi.yaml](openapi.yaml) | The API, as an OpenAPI 3.0 specification |
| [sandbox/](sandbox/) | A PHP + MySQL sandbox with the same paths, fields and errors as ATH Móvil's API, plus the split |

*ATH Móvil and ATH Business are trademarks of Evertec. This is an independent proposal by GANA Consulting; the
sandbox is not an Evertec product and moves no real money.*

## Try it in five calls

Sandbox address: **`https://ganaconsulting.com/projects/athm-partner-split-api/sandbox`** (below as `$B`). Every call is `POST` with a JSON body. Demo keys:

| | |
|---|---|
| Merchant public token | `sandbox-merchant-public-0001` |
| Merchant private token | `sandbox-merchant-private-0001` |
| Partner ID | `MYSHOP-0001` |
| Partner key (header `X-Partner-Key`) | `sandbox-partner-key-0001` |

The demo merchant ("Taller Demo PR") has already linked the demo partner with a 1% ceiling.

**1. Open a $185.00 payment carrying a $0.93 partner fee**

```bash
curl -X POST "$B/api/business-transaction/ecommerce/payment" \
  -H "Content-Type: application/json" -H "X-Partner-Key: sandbox-partner-key-0001" \
  -d '{"env":"production","publicToken":"sandbox-merchant-public-0001","total":185.00,"phoneNumber":"7875551234",
       "metadata1":"RO-1-00000042","partner":{"partnerId":"MYSHOP-0001","feeAmount":0.93}}'
```

→ `{"status":"success","data":{"ecommerceId":"…","auth_token":"…"}}`. Keep both.

**2. Play the customer approving in the app** (sandbox only; in production the customer taps Approve)

```bash
curl -X POST "$B/sandbox/approve" -H "Content-Type: application/json" -d '{"ecommerceId":"<ecommerceId>"}'
```

**3. Authorize — the money is taken and split**

```bash
curl -X POST "$B/api/business-transaction/ecommerce/authorization" -H "Authorization: Bearer <auth_token>"
```

→ `"ecommerceStatus":"COMPLETED"`, `"total":"185.00"`, `"partnerFee":"0.93"`, `"merchantNet":"184.07"`, `"referenceNumber":"…"`.

**4. Refund half, giving back the partner's share**

```bash
curl -X POST "$B/api/business-transaction/ecommerce/refund" -H "Content-Type: application/json" \
  -d '{"publicToken":"sandbox-merchant-public-0001","privateToken":"sandbox-merchant-private-0001",
       "referenceNumber":"<referenceNumber>","amount":"92.50","refundPartnerFee":true}'
```

→ `"refundedAmount":"92.50"`, `"partnerFeeRefunded":"0.47"`, `"merchantRefunded":"92.03"`.

**5. The partner's fee report**

```bash
curl -X POST "$B/api/business-transaction/partner/fees" -H "Content-Type: application/json" \
  -H "X-Partner-Key: sandbox-partner-key-0001" -d '{"partnerId":"MYSHOP-0001"}'
```

→ each payment's fee and refunds, and `totals` (`partnerFees`, `partnerFeesRefunded`, `net`).

**Things the sandbox refuses** (as ATH Móvil would): a fee over the merchant's ceiling
(`"partner.feeAmount 2.00 is over the 1.00% this merchant allows (1.85)."`), a fee without the partner key, a fee from a
partner the merchant unlinked (`/partner/unlink`, then `/partner/link` to link again), authorizing a ticket nobody
approved, refunding more than is left. A payment without `partner` works exactly like today's API.

Errors use ATH Móvil's envelope: `{"status":"error","message":…,"errorcode":…,"data":null}`. Codes: `BTRA_0031` as the
real API; `PTNR_…` for the proposed partner errors; `SBX_…` sandbox only. Tickets expire after 10 minutes (read as
`CANCEL`), like the real API's default timeout. The sandbox doesn't send webhooks; the proposed webhook fields are the
same as `findPayment`'s.

## Run your own sandbox

Needs PHP 8.1+ and MySQL 5.7+ / MariaDB 10.3+, on Apache with `mod_rewrite` (any shared host works).

1. Create an empty MySQL database and a user for it.
2. Run [`sandbox/schema.sql`](sandbox/schema.sql) in it (it creates the tables and the demo merchant and partner;
   running it again resets the sandbox).
3. Upload the `sandbox/` folder, copy `config.sample.php` to `config.php` and fill in the database.
4. Open the folder's address: `GET` answers a short description with the demo keys.

## Contact

**GANA Consulting** builds and supports integrations, APIs, legacy connections, and features for apps that already
exist. info@ganaconsulting.com · https://ganaconsulting.com
