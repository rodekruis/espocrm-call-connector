# Decisions

- Start with the official EspoCRM extension template.
- Target EspoCRM 9.3 and 10 with PHP 8.3 or later, matching the EspoCRM
  9.3.0, 9.3.11 and 10.1.1 Composer requirements; no additional PHP extensions
  are required. Versions earlier than 9.3 are not claimed.
- Use separate Docker Compose projects and persistent volumes for each major
  version; never share an existing EspoCRM instance or its database.
- EspoCRM 10 requires separate data, custom and client/custom mounts for
  automatic installation; EspoCRM 9 uses the image's full-site volume.
- The machine routes are registered for isolated development testing, with
  the integration disabled by default. Do not use the extension in production
  before end-to-end acceptance, security and performance checks are complete.
- The client bundle contains the call panel and is registered through the
  grouped popup provider.
- The template's development instance and Docker are separate workflows.
  Build with the template and install the ZIP in Docker.
- The empty package installs and the admin API responds on 9.3.11 and 10.1.1;
  both WebSocket ports respond and `useWebSocket` is enabled. This does not
  establish compatibility of future call-processing or popup functionality.
- Both versions expose `Espo\Core\Api\Action::process`, route
  `actionClassName`/`noAuth`, `Request::getBodyContents`, `getHeader` and
  `getServerParam`, and `ResponseComposer::json`. The route processor sets the
  system user for a resolved no-auth request. Body length must be checked
  before parsing, and form bodies must be handled explicitly.
- EspoCRM 9.3 and 10 popup providers implement
  `Espo\Tools\PopupNotification\Provider::get(User): array` and return `Item`
  instances. Register a grouped provider: the grouped service ignores
  providers without `grouped: true`. The default grouped polling interval is
  15 seconds and is configurable through `popupNotificationsCheckInterval`.
- Register the WebSocket topic in `metadata/app/webSocket.json`. Both versions
  provide `Submission::submit(topic, userId, data)` for targeted delivery.
  Connector WebSocket delivery and polling with WebSocket disabled were
  exercised in the local EspoCRM 10 browser.
- EspoCRM 9.3 and 10 define an indexed phone-number `numeric` column; EspoCRM
  10 relates records through `entity_phone_number`. A leading
  wildcard suffix query cannot use a normal B-tree index for the suffix;
  performance must be measured and an indexed strategy designed before
  relying on it for the endpoint's latency target.
- Both versions include Espo's phone sanitizer and Brick/libphonenumber.
  Their parser handles the specified Lebanese examples, but the sanitizer
  takes an ISO region rather than the connector's configurable calling code
  and trunk prefix, and can leave inputs unchanged on parse failure.
  Espo's `EntityLookup` looks up the exact stored number, so it does not
  cover mixed legacy formats. Keep the specified connector normalization and
  matching rules for now rather than silently changing those semantics.
- Call `duration` is computed from `dateStart` and `dateEnd`; contacts and
  users are separate many-to-many links, while `parent` is polymorphic.
- Integration settings are stored on the `Integration` entity in `data` and
  `enabled`. Its normal service is admin-only and clears password-type fields
  from reads; the entity itself stores arbitrary data directly. Do not assume
  password metadata encrypts the stored value. Create the record explicitly on
  installation, and verify secret handling before exposing an endpoint.
- Installation creates a disabled Integration and a random, encrypted
  `CallConnectorAccessKey` AppSecret, preserving existing values on reinstall.
  Administrators must replace the generated secret with a known value before
  configuring a telephony client; it is not revealed by this extension.
- The dedicated Administration section wraps the native Integration editor.
  The extension ZIP installs both the UI and backend metadata. BeforeInstall
  validates the User layout; AfterInstall preserves settings and adds missing
  mapping fields to that layout without replacing existing panels.
- Native User import is disabled by EspoCRM by default. In isolated 9.3 and 10
  tests, temporarily enabling it allowed an update-only CSV keyed by User ID
  to update an extension and report an unknown ID without creating a user.
  The generic wizard also permits user creation and unrelated User updates;
  leave User import disabled until a restricted workflow is designed.
- Event processing locks the Integration row before duplicate detection and
  correlation, serializing event processing to prevent duplicate Calls. A
  20-request duplicate test passed on 9.3; its throughput and the p95
  endpoint target remain unmeasured.
- An event with no external ID must name an existing Espo Call. Rejecting a
  nonexistent ID avoids creating a new, uncorrelatable Call on every retry.
- Preferences fields are extended through entity metadata; the core detail
  layout is a list of panels. Avoid replacing core layouts without an
  upgrade-safe merge mechanism.
- Scheduled jobs are registered in `metadata/app/scheduledJobs.json`.
  Data-less jobs implement `Espo\Core\Job\JobDataLess::run()`. EspoCRM 10's
  populator creates records only for `isDefault` jobs with a schedule; create
  missing records explicitly during extension install for both versions.
- The sweeper touches only Calls marked `callConnectorManaged`; Calls from
  older development builds are not backfilled. Event cleanup physically
  removes expired live and soft-deleted event rows, not Calls. Both jobs use
  the Integration-row lock shared with event processing.
- Uninstall disables the integration and its scheduled jobs. The Espo rebuild
  retained synthetic Calls and event rows on 9.3.11 and 10.1.1; reinstall
  retained them and left jobs inactive. An in-place reinstall skips the
  uninstall script and preserves the enabled setting and job schedule.
- For admin-only editing use `metadata/entityAcl/User.json` with
  `nonAdminReadOnly`; `entityDefs` alone does not enforce that restriction.
  Verify the rule against both versions and protect all write paths.
- The local 10.1.1 instance contains three synthetic regular users, an
  operator role, a supervisor team and five synthetic Contacts. The local
  `phoneNumberInternational` setting was temporarily disabled to seed
  national-format numbers, then restored. It is not an extension requirement.
- Do not add PHP extensions or PHP configuration requirements. Run PHPUnit
  in the existing EspoCRM Docker PHP image when the host lacks test extensions.
- WebSocket is an optional EspoCRM feature, not an extension prerequisite;
  notifications must also work through EspoCRM's normal polling.
- Event-log reads are restricted to administrators and writes through its
  record controller are forbidden. EspoCRM 10.1's `Acl::checkAdmin` also
  enforces admin scope; 9.3 uses the built-in audit-log `isAdmin` pattern.
- User-visible event, Call and preference labels have English and Arabic-locale
  English placeholders. The placeholders still need translation.
- Caller matching currently uses a suffix search and rechecks normalized
  numbers. It has not yet been performance-tested at production data volume.
- The call panel uses a distinct Ocean header and a compact note area.
  It has no lead-creation action. Existing Lead matching remains optional;
  Contact is the default match type.
- The call-panel preview uses a Source Sans font stack but does not bundle the
  font or an official Red Cross logo. The local Espo theme may use a fallback
  font, and the panel has no bottom-left logo. Brand compliance needs an
  approved asset and font before release.
- The panel uses the standard Contact creation modal and prefills an
  international number. The connector links the saved Contact only if it
  still matches the caller. A changed phone number or insufficient read
  access can prevent linking, and the error is shown to the operator.
- Account creation also uses the standard modal and only links an Account
  with the caller's number and read access. An Account becomes the Call's
  parent; a linked Contact remains a Call attendee regardless of creation
  order. Existing account matching is not included in automatic caller matching.
- Save appends a note and shows a link to the full Call; Cancel closes the
  panel without changing or deleting the Call. The discard API remains
  available, but its button is no longer in the panel.
- Popup labels are in `Global`, not the administrator-only event scope:
  Espo does not send that scope's translations to regular operators.
- A ringing Call is unassigned, so an operator with only own-Call read
  access cannot see its details until it is assigned. Ringing notifications
  require a role granting access to the unassigned Call, such as a suitable
  team-based role and Call team. The connector does not bypass Call ACL.
- Notes are appended after reading the current Call through the standard API.
  When Espo optimistic concurrency is enabled on Call, the version header is
  sent; without it simultaneous edits can overwrite one another.
