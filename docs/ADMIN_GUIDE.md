# Call Connector: administrator guide

This is a development guide. The extension is not ready for production or real
caller data. Test on a separate EspoCRM instance.

## Install

Build the package as described in the [README](../README.md), then install the
ZIP under Administration > Extensions. Installation creates a disabled
integration, an encrypted `CallConnectorAccessKey` app secret and two active
scheduled jobs. Existing settings and jobs are preserved on an in-place
reinstall.

Replace the generated key under Administration > App Secrets with a known,
random value of at least 32 characters. Share it securely with the telephony
team; do not put it in a URL, source file, log or support ticket. Enable
the connector only after configuring and testing the key and network
restrictions. Open Administration > Call Connector > Settings. Settings can
be edited and saved while the connector is disabled. The connector is not listed
under Integrations. Its existing settings record is retained during upgrades.
Select the information icon beside a setting for an explanation.

The Call center connection section in the right-hand setup help shows the POST endpoint based on the configured
Site URL, authentication headers, a JSON template, field requirements and a
synthetic answered-call example. The panel never displays the secret. Use a
call-center-reachable HTTPS URL outside local testing; a localhost URL is not
reachable from the call center.

The IP allow-list accepts IP addresses or CIDR ranges, one per line. An empty
list allows every source IP. The connector checks the direct `REMOTE_ADDR`;
it does not trust `X-Forwarded-For`. A reverse proxy must therefore be
considered in the network design. Restrict access to the machine endpoints at
the network layer; the extension does not provide rate limiting.

## Settings and users

Configure the country calling code, trunk prefix, minimum national length and
optional prefix-stripping regular expressions for the calling environment.
`matchEntityTypes` defaults to Contact; optional existing Lead matches do not
enable Lead creation. The correlation window controls the fallback matching
of answered events without a shared call ID; ended events require a matching
identifier. Team IDs, when configured, are added to
new Calls. Stale-call and event-retention settings default to 15 minutes,
4 hours and 30 days respectively.

Map each active operator on their User form using the Call Connector agent
login ID and extension fields. The login ID sent by the telephony system is
matched first to the explicit mapping, then to the Espo username if username
matching is enabled. The extension is a fallback when no login matches.
Duplicate or unknown matches do not receive a popup. Mapping fields are
admin-managed; notification preference fields are not yet exposed in the
standard Preferences layout.

When a mapped operator answers, the connector adds them as a Call attendee
and sets their acceptance to Accepted. On a transfer, each mapped answering
operator is accepted. Unanswered calls are not created by the current API.

On installation and upgrades, the package checks the existing User detail
layout and adds only missing mapping fields. Other panels and fields are
preserved. Administrators can move the fields with Layout Manager. A separate
layout set may need its own adjustment.

EspoCRM does not normally offer Users in its import wizard. In isolated tests
on 9.3 and 10, temporarily enabling User import and selecting **Update Only**
updated an existing user by record ID and reported an unknown ID without
creating it. The general importer also offers user creation and updates to
other User fields, with **Create Only** as its default. This extension does
not enable User import globally. A safe, restricted bulk-mapping workflow
still needs to be designed and reviewed before production use.

Give operators access to the relevant Calls and Contacts, including field
permissions. Account creation also requires Account-create and Call-parent edit
permissions.

WebSocket is optional. When disabled, Espo's grouped notification polling
applies; the default interval is 15 seconds. When enabled, restart the WebSocket
service after installing or upgrading the extension so it loads the connector's
notification topic, and refresh already-open operator sessions. See the
[README](../README.md#restart-websocket) for deployment-specific instructions.
Check the WebSocket service, topic configuration and browser connection if push
delivery fails.

## Maintenance and removal

The stale-call job runs every five minutes and processes batches of up to
100 Calls per category. It marks old unanswered Calls from earlier connector
versions as missed, closes stale answered Calls and dismisses old pending
popups. Only Calls bearing the
connector-managed marker are swept. Calls created by older development builds
before this marker was introduced are not backfilled.

The daily retention job permanently removes expired event rows, including
soft-deleted rows, in batches of 500. It never deletes Calls. Raw event data
can include caller information; select a retention period appropriate to the
deployment.

Uninstall disables the integration and its scheduled jobs; Calls and event
data remain in the database. After reinstalling an uninstalled package, review
the settings and explicitly reactivate the jobs and integration when ready.
Removing retained fields or tables is a separate, destructive database
operation: back up the database and plan it with the Espo administrator.

## Troubleshooting

| Symptom | Check |
| --- | --- |
| 401 | Key matches the `CallConnectorAccessKey` App Secret and is sent in the header or body. |
| 403 | The direct source IP is permitted; for popup actions, check the operator's Call and target-record access. |
| 400 on `ended` | The `externalCallId` matches a retained earlier event, or `espoCallId` identifies an existing Call. Caller number alone cannot match an end. |
| 503 | The integration is enabled. |
| `unknown_agent` | The agent is active and its login ID, username or extension matches. |
| No popup | The event is addressed to the signed-in user, popups are enabled, and the user can read the Call. Check WebSocket or polling. |
| Record created but not linked | The saved number must still match the caller; check record-read and Call-edit permissions. |

The event log is administrator-only. Check it and the Espo application log
for troubleshooting without sharing sensitive caller information.
