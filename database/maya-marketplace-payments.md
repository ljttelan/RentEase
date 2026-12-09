# Maya marketplace payments

RentEase uses Maya Checkout for monthly renter payments. The hosted checkout collects card details and offers the payment methods enabled for RentEase's Maya account, including card, Google Pay, and GCash when available. Card details are entered on Maya, never in RentEase. The booking-fee screen is a demo-only report sent to the admin for review. Submitting it counts as paid only for demo reservation status: the home is reserved after submission, not while the renter is deciding whether to pay. No real booking-fee payment is collected or recorded as received in that demo flow. For real payments, renters may not request a refund during the first 24 hours after an admin accepts the payment. From 24 hours through 7 days after acceptance, renters may submit a problem-based refund request for admin review; eligibility and approval are determined by an admin. Requests after 7 days are not available under the standard policy. Admins may make an exception at any time. When a refund is approved or an admin makes an exception, the admin sends the money outside RentEase and records the transfer reference and reason. Refunding a payment removes it from the amount counted as rent paid. This policy applies to booking fees and rent payments. The booking fee remains separate and does not reduce rent. An admin verifies successful monthly-rent receipts in Maya Business Manager, transfers the owner share separately, and records the transfer reference in the admin dashboard. RentEase does not hold funds in a Maya escrow product, issue refunds through a payment gateway, or verify payments automatically.

## Database

For an existing installation, apply `maya-marketplace-payments.sql` once after the rental-payment tables have been created, then apply the updated `rental-payments.sql` to create the demo booking-fee review table. Apply `rental-payment-refunds.sql` once to enable refund recording, followed by `rental-payment-refund-policy.sql` once to enable renter requests, the 24-hour/7-day window, and admin request review. Existing installations with that table should also apply `demo-booking-fee-admin-review.sql` to route pending demo reports through admin review, `rental-request-cancellation.sql` for renter cancellation, `demo-payment-required-for-reservation.sql` to release listings held by unpaid booking-fee requests, `rental-payment-reminders.sql` to enable demo overdue-rent reminders, and `user-reports.sql` to enable account reports and admin review. Fresh installs using `schema.sql` include the current workflow.
Apply `listing-bookmarks.sql` once on existing installations to allow renters and homeowners to save listings. Fresh installs using `schema.sql` include the bookmarks table. The public Profile area in renter and homeowner dashboards contains the saved-homes panel.

## Refund policy for future Terms and Conditions

The signup Terms & Conditions dialog summarizes this refund policy: refund requests cannot be submitted during the first 24 hours after an admin accepts a payment. From 24 hours through 7 days after acceptance, a renter may submit a request explaining the problem; an admin reviews the issue and decides whether it qualifies. The standard request window closes after 7 days, after which the payment is non-refundable under the standard policy. Admins retain discretion to issue a refund as an exception at any time. This applies to booking fees and rent payments. The admin must send the refund outside RentEase and record the transfer reference. Demo submissions are not actual payments and cannot be refunded. The dialog copy is a user-facing summary, not a substitute for complete legal terms; obtain legal review before publishing or relying on it as the final agreement.

Demo rent reminders appear in the renter's in-app notifications only; they do not send email or collect payment. Admins can send one warning per unpaid rent period; outside the normal seven-day due window, this is an admin override. Overdue reminders are available after the seven-day grace period and can be resent after 24 hours. From the listing overview, admins can end any active rental at any time after confirmation; this marks the request completed, records when it ended, and makes the home available while preserving the renter account and payment history. Both the renter and homeowner receive an in-app alert with a link to submit their mutual rental rating. The red dot clears when a participant opens Alerts and remains cleared after reload; the rating reminder stays available until they submit their rating. Existing installations should apply `database/rental-completions.sql` and `database/rental-rating-notification-views.sql`.

Admins can assign listings to active property-owner accounts. Renters and property owners can report another account from a listing or conversation; reports are reviewed manually. Confirming a violation does not suspend an account unless the admin explicitly chooses suspension. Suspended users are signed out of protected app pages and may be reactivated from the admin Commands workspace.

## Configuration

Set these variables in the environment inherited by the PHP/Apache process, then restart Apache:

- `MAYA_ENVIRONMENT`: `sandbox` for testing; use `production` only after a successful sandbox end-to-end test.
- `MAYA_SECRET_KEY`: the secret key for the matching Maya environment.
- `RENTEASE_PUBLIC_URL`: the absolute base URL for this RentEase installation. Maya redirects the renter's browser back to this site.

Keep the secret key outside the web root and source control. Do not put credentials in PHP files, `.htaccess`, or chat. Production requires an HTTPS `RENTEASE_PUBLIC_URL`.

## Payment and payout steps

1. A renter's or homeowner's approval moves the request to the demo booking-fee step without reserving the home. When the renter submits the demo report, RentEase marks the home Reserved and sends the report to the admin; no real booking-fee payment is processed.
2. The admin approves or rejects the demo report. Approved reports go to the homeowner, who can approve the rental and wait for rent or request the full first month's rent.
3. Monthly-rent checkout starts from the renter dashboard. The admin checks Maya Business Manager and confirms only a successful matching payment in RentEase.
4. Verified payments appear in the admin payout queue when an owner is associated with the listing.
5. The admin sends the owner payout through Maya Business Manager and records its transfer reference. Owners can see whether each payment is held for payout or released.
6. If Maya confirms that a checkout did not complete, the admin marks it not received so the renter can retry.

Do not enable production payments until the configured account and the full collection, verification, and payout workflow have been tested.
