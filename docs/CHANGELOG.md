# Changelog

## 0.1.3 - test release

- Restricted new events to `answered` and `ended`; an unmatched end is rejected
  instead of creating a missed Call or correlating by caller number.
- Removed the optional caller lookup endpoint; call processing and popups
  continue to match callers without it.
- Expanded administrator installation and API documentation and updated the
  proposed Cisco setup guide.

## 0.1.2 - test release

- Removed the Integrations listing while preserving stored settings on upgrade.
- Added the installation-specific endpoint, authentication instructions,
  JSON template, field requirements and synthetic example to Settings.
- Grouped the connection details with the setup help beside the settings form.

## 0.1.1 - in development

- Mark each mapped answering operator's Call attendance as Accepted.
- Added a dedicated native Administration section and made agent mapping
  fields available on the existing User form without replacing custom panels.
- Added install-hook layout validation and idempotent layout updates. Tested
  in-place upgrades on EspoCRM 9.3 and 10.
- Tested native update-only User CSV import in isolation; User import remains
  disabled because the general importer can also create and change users.
- Tested that missing and ambiguous agent mappings do not target a popup.

## 0.1.0 - in development

- Initialized the extension template and added an isolated Docker test setup.
- Built and installed the empty package on EspoCRM 9.3.11 and 10.1.1.
- Investigated API, popup, phone storage and ACL internals and seeded the
  local EspoCRM 10 instance with synthetic operators and contacts.
- Added the initial phone normalization component and unit tests.
- Added caller matching and agent lookup with transactional integration tests.
- Added validation and authentication primitives and a pure call-state model.
- Added Call, User, Preferences and event-log metadata, event layouts, labels,
  and an administrator-only event controller. Installed and tested the model
  on EspoCRM 9.3.11 and 10.1.1.
- Added a Call writer for creating and linking Calls and persisting state
  transitions. It is not connected to an endpoint yet.
- Added a correlation component and a bottom-right call-panel view.
- Added a disabled-by-default integration and an encrypted AppSecret for the
  machine key; reinstalling preserves both.
- Added configurable country code, national trunk prefix, minimum length and
  prefix patterns. Event processing and lookup use the same phone settings.
- Added transactional event processing and machine action classes. Tests cover
  authentication, request validation, lookup and duplicate handling on both
  supported versions. Machine routes are registered for local testing.
- Checked concurrent retries on the isolated 9.3 instance: 20 identical events
  produced one event and one Call. This does not establish a latency target.
- Added simulator requests and a scenario runner, exercised against local
  EspoCRM 9.3 and 10 instances with synthetic data.
- Added targeted live notifications and authenticated, ACL-checked popup
  actions. Local EspoCRM 10 browser tests exercised note saving, contact
  linking and creation, follow-up, discarding a call and polling fallback.
  Two regular operator sessions exercised handoff, restricted Contact
  visibility and auto-open. Fixed translations missing for non-admin users.
- Constrained the call popup to a compact, responsive bottom-right card.
- Replaced the Open call and Discard buttons with Save and Cancel, and added
  Account quick-create with permission and phone-match checks.
- Added stale-call and event-retention jobs. Complete documentation and full
  acceptance and security testing remain outstanding.
- Removed the open-call follow-up section from the popup. Added a direct native
  Administration entry and setup instructions; settings can be saved while the
  connector is disabled.
