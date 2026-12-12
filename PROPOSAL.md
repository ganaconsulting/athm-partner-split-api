# Proposal: Partner Split for the ATH Móvil Payment Button

> Prepared by GANA Consulting for Evertec's ATH Business team · December 2026 · Version 0.1

## In one sentence

Let a software platform that builds ATH Móvil into its product receive a small fee on the payments it brings,
with **one approval by the customer** and the money split between the business and the platform at authorization —
the same thing Stripe, Square and PayPal already offer their platform partners.

## The problem today

Puerto Rico businesses increasingly run on software platforms: shop management, point of sale, booking, invoicing.
Those platforms are how most new merchants will start taking ATH Móvil online. Today a platform can integrate the
Payment Button with each merchant's own keys (Evertec confirmed this works, with no contract and no platform charge),
but it has **no way to earn on the payments it brings**. Its only options are poor ones:

| Option | What goes wrong |
|---|---|
| Ask the customer to approve a **second** ATH Móvil payment for the platform's fee | Two approvals for one bill; a fee under $1.00 is refused (the API's minimum is $1.00, and 0.5% of anything under $200 is less); one can succeed while the other expires. |
| Bill each merchant afterwards | A separate invoice, collections, and a cost the merchant only sees later. |
| Add the fee to the customer's bill | A surcharge — against ATH Móvil's promise that paying a business is free for the customer. |

So platforms promote the processors that do pay them (Stripe, Square, PayPal), and ATH Móvil is left as an
afterthought or a manual "send it to our number" option.

## What the other processors do

| Processor | How a platform earns | Merchant consent |
|---|---|---|
| **Stripe** (Connect) | `application_fee_amount` on the payment: Stripe takes it out of the charge and sends it to the platform. On a refund, the platform can return its fee (`refund_application_fee`). | The merchant connects to the platform once (OAuth / Connect onboarding). |
| **Square** | `app_fee_money` on the payment: Square sends that amount to the developer's account. | The seller authorizes the developer's app with OAuth, including a permission for additional recipients. |
| **PayPal** (Commerce Platform) | `platform_fees` on the order's payment instruction: PayPal pays the platform its fee from the order. | The merchant is onboarded through the platform's partner referral. |

All three work the same way: **one charge, one approval, the processor splits it**, and only with the merchant's
consent. The customer never sees two payments.

## What we propose for ATH Móvil

Nothing that exists today changes. A merchant or platform that doesn't use the partner fields sees no difference.

1. **Partner registration (once).** Evertec registers an integration partner and issues a **partner ID** and a
   **partner key**. The partner names the ATH Business account that receives its fees.
2. **Merchant consent.** A merchant links a partner — a screen in the ATH Business app, or a "Connect with ATH Móvil"
   page — seeing the partner's name and the **most it may take** (for example 1%). The merchant can unlink at any time.
3. **The split, on the existing `/payment` call.** One optional object, plus the partner key in a header:

   ```json
   POST /api/business-transaction/ecommerce/payment
   X-Partner-Key: <partner key>

   {
     "publicToken": "<the merchant's public token>",
     "total": 185.00,
     "phoneNumber": "7875551234",
     "metadata1": "RO-1-00000042",
     "items": [ … ],
     "partner": { "partnerId": "MYSHOP-0001", "feeAmount": 0.93 }
   }
   ```

   The customer approves **$185.00, once**. At `/authorization` ATH Móvil credits **$184.07** to the merchant and
   **$0.93** to the partner. ATH Móvil refuses a fee above the merchant's limit or from a partner the merchant hasn't linked.
4. **The split in every answer.** `findPayment`, `/authorization` and the webhook add `partnerFee`, `merchantNet` and a
   `partner` object, so the merchant, the partner and Evertec reconcile the same numbers.
5. **Refunds.** `/refund` takes an optional `"refundPartnerFee": true`: the partner gives back its share in proportion.
   Refund $92.50 of the $185.00 → $0.47 from the partner, $92.03 from the merchant.
6. **A fee report for the partner.** One call listing the fees received per payment and per day.

The fee is a small share of the merchant's payment, never an amount added to the customer's bill.

## What Evertec gains

- **More merchants, onboarded by others.** Every platform that earns on ATH Móvil has a reason to put ATH Móvil first
  and to sign its merchants up.
- **Parity with Stripe, Square and PayPal** for the platforms deciding which payments to build in.
- **Control stays with Evertec and the merchant:** partners are registered by Evertec, every link is the merchant's
  choice, the merchant sets the ceiling, and every fee is visible in the payment record.
- **Small change:** one optional object on an existing call, and fields added to existing answers.

## See it working

- **Specification:** `openapi.yaml` in this repository (OpenAPI 3.0).
- **Sandbox:** a working copy of the Payment Button API with the partner split added, with the same paths, fields
  and error envelope as the real API: https://ganaconsulting.com/projects/athm-partner-split-api/sandbox.
  A step-by-step walkthrough is in `README.md`.
- **Demo keys** (sandbox only): merchant public token `sandbox-merchant-public-0001`, private token
  `sandbox-merchant-private-0001`; partner ID `MYSHOP-0001`, partner key `sandbox-partner-key-0001`.

## Open questions for Evertec

1. Should the fee be a fixed amount per payment (as proposed), a percentage, or either?
2. Should merchant consent live in the ATH Business app, on a web page, or both?
3. Who pays ATH Móvil's own processing fee on the partner's share — the merchant (simplest), or the partner?
4. Should the partner receive its fee per payment or as a daily settlement?

## Contact

GANA Consulting — integrations, APIs, legacy connections, and support for existing apps.
info@ganaconsulting.com · https://ganaconsulting.com

*ATH Móvil and ATH Business are trademarks of Evertec. This is an independent proposal; the sandbox is not an
Evertec product and moves no real money.*
