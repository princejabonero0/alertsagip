# SagipAlert Test Checklist

Use seeded accounts and PostgreSQL demo data only in development. Reset the database before each role test.

## Guest reporter

- [ ] Report form loads without authentication.
- [ ] English/Cebuano toggle changes labels.
- [ ] Phone number validation accepts 09xxxxxxxxx and normalizes to +63 format.
- [ ] OTP is required before guest submission.
- [ ] Expired OTP is rejected.
- [ ] Five wrong OTP attempts lock the verification attempt.
- [ ] Guest submission returns an incident code and private tracking link.
- [ ] Tracking token works only for the matching report.
- [ ] Tracking link cannot access unrelated incidents or responders.
- [ ] Panic report captures GPS, type, and verified phone number.
- [ ] Optional description/photo can be added after initial submission.
- [ ] Reported phone appears masked after retention is processed.
- [ ] Blacklisted phone receives a clear rejection.

## Offline reporting

- [ ] Report is queued in IndexedDB when internet is unavailable.
- [ ] UI clearly displays queued status and count.
- [ ] Report submits automatically after connectivity returns.
- [ ] `client_report_id` prevents duplicate submission retries.
- [ ] Queued record is removed only after successful submission.
- [ ] Offline report displays as synced after submission.

## Rate limiting and duplicate detection

- [ ] More than the configured reports-per-phone rate limit returns 429.
- [ ] IP/device limits are enforced where configured.
- [ ] Same type and location within radius/time creates a duplicate suggestion.
- [ ] Duplicate detection never merges or deletes reports automatically.
- [ ] Original reports remain visible after a confirmed merge.
- [ ] Linked reporters receive status updates.

## Registered resident

- [ ] Registration validates email, phone, name, and password length.
- [ ] Login works with resident demo account.
- [ ] Resident sees only personal report history.
- [ ] Resident notifications load and can be marked read.
- [ ] Profile phone and language update successfully.
- [ ] Resident cannot access dispatcher, responder, or admin routes.

## Authentication and account management

- [ ] Five failed logins lock the account for fifteen minutes.
- [ ] Logout destroys the PHP session.
- [ ] Password reset uses an expiring hashed token.
- [ ] Reset revokes existing refresh/session security where applicable.
- [ ] Admin can create user accounts and assign roles.
- [ ] Admin can create responder units.
- [ ] Admin can activate/deactivate accounts.
- [ ] Admin cannot deactivate their own account.
- [ ] Every state-changing API rejects missing/invalid CSRF.

## Dispatcher

- [ ] Queue is sorted by priority and creation time.
- [ ] Incident detail displays only authorized reporter/contact data.
- [ ] Contact detail access creates an audit record.
- [ ] Contact attempts record dispatcher, method, outcome, notes, and timestamp.
- [ ] Verified status requires priority and severity.
- [ ] Rejected status requires a reason.
- [ ] Needs More Information status is saved and tracked.
- [ ] Status history cannot be edited or deleted.
- [ ] Search/filter works for date, type, status, priority, and barangay.
- [ ] Archive/export returns only authorized records.

## Duplicate linking

- [ ] Possible duplicate appears on incident detail.
- [ ] Confirm merge retains original incident and report records.
- [ ] Dismiss duplicate changes the link status and does not merge records.
- [ ] Invalid or self-link merge is rejected.
- [ ] Merge action is recorded in audit logs.

## Dispatch and assignment

- [ ] Suggestions rank only Active responders.
- [ ] Distance and ETA are shown as suggestions only.
- [ ] Dispatcher manually confirms assignment.
- [ ] Double assignment is rejected for an already-live responder.
- [ ] Inactive responder cannot be assigned.
- [ ] Busy responder cannot be assigned.
- [ ] Assignment timeout creates a timed-out assignment and escalation alert.
- [ ] High/Critical escalation appears prominently.
- [ ] Alert remains open until acknowledged or reassignment resolves it.

## Responder assignment

- [ ] Responder receives in-app assignment notification.
- [ ] Pending assignment appears in responder queue.
- [ ] Accept changes assignment to Accepted and incident to Accepted.
- [ ] Decline requires a non-empty reason.
- [ ] Decline releases responder to Active and creates escalation alert.
- [ ] Responder can move from En Route to On Scene to Resolved.
- [ ] Invalid status transitions are rejected.
- [ ] Responder cannot set themselves inactive while handling a live assignment.

## Live GPS tracking

- [ ] Browser GPS request appears only after active assignment.
- [ ] Pings are accepted every 5–10 seconds.
- [ ] Pings faster than server minimum are throttled.
- [ ] Invalid coordinates are rejected.
- [ ] Reporter tracking link receives responder position.
- [ ] Dispatcher/admin live location endpoints return data.
- [ ] Unassigned responder is denied live location access.
- [ ] Resident or guest cannot access an incident assigned to another report.
- [ ] Tracking stops at Resolved and Closed.
- [ ] Location history is purged after configured retention period.

## Incident documentation and feedback

- [ ] Responder activities are timestamped and attributed.
- [ ] Resolution outcome is recorded.
- [ ] Incident timeline includes every status change.
- [ ] Reporter can rate resolved incident 1–5.
- [ ] Optional comment is recorded.
- [ ] Feedback is included in reports and analytics.

## SMS and notifications

- [ ] Default console provider logs outgoing messages.
- [ ] Report received SMS is logged.
- [ ] Verified, assigned, En Route, On Scene, and Resolved messages are queued/deduplicated.
- [ ] SMS logs contain provider, status, attempts, timestamps, and errors.
- [ ] Tracking-link-bearing SMS body is removed after configured purge.
- [ ] Registered resident gets in-app updates for status changes.

## Analytics and exports

- [ ] Dashboard totals reconcile with incident records.
- [ ] Incident count by type/barangay is accurate.
- [ ] Average response time uses timestamp differences consistently.
- [ ] Decline rate matches assignment records.
- [ ] Responder unit workload is accurate.
- [ ] Heat map renders authorized incident coordinates.
- [ ] CSV export downloads valid UTF-8 CSV.
- [ ] PDF/print export contains report filters and incident rows.

## Privacy and administrator controls

- [ ] Phone masking updates only old report records.
- [ ] Location purge removes records older than configured period.
- [ ] Retention setting updates are audited.
- [ ] Admin can view audit logs.
- [ ] Audit log update/delete operations are blocked.
- [ ] `verify_audit_chain()` returns NULL for intact chain.
- [ ] Administrator contact-details access is audited.

## Access-restriction tests

- [ ] Guest cannot call dispatcher/responder/admin APIs.
- [ ] Resident cannot view another resident's incident history.
- [ ] Responder cannot view unassigned incident details.
- [ ] Dispatcher cannot change responder availability.
- [ ] Dispatcher cannot create/deactivate accounts unless administrator.
- [ ] Responder cannot access administrator analytics.
- [ ] Unknown/expired tracking tokens return 404 or 400.
- [ ] Direct database access is limited to least-privilege app role.

## Security tests

- [ ] SQL injection input is returned as ordinary text or validation failure.
- [ ] Stored `<script>` input is output-encoded and does not execute.
- [ ] CSRF is required for login, logout, report, assignment, and status mutations.
- [ ] Secure cookie flags are present behind HTTPS.
- [ ] Session expires after configured TTL.
- [ ] Password reset tokens are never stored raw.
- [ ] Tracking/OTP values are never stored raw.
- [ ] Password hashes use Argon2id or compatible bcrypt seed verification.

## PWA tests

- [ ] PWA installs only through HTTPS or approved local development.
- [ ] Manifest loads and icon/metadata are valid.
- [ ] Service worker registers successfully.
- [ ] Offline shell opens with clear connectivity limitations.
- [ ] IndexedDB queue survives browser refresh.
- [ ] Browser GPS permission denial produces user-facing error.
- [ ] Mobile layout remains usable at 360 px width.
- [ ] Large emergency/report/accept/decline controls are accessible.
