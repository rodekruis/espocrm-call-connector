# Call Connector

An experimental EspoCRM extension for connecting contact-centre call events
to CRM Calls. The development package receives authenticated call events,
matches callers and displays an operator-specific call panel. Operators answer
or decline calls in their telephony terminal, not in EspoCRM. The panel supports
linking an existing match, creating a Contact or Account, and appending a note.
Save shows a link to the Call; Cancel closes the panel
without deleting the Call.
It does not create Leads.
The integration is disabled by default.

This is not production-ready: complete configuration and operator
documentation, and full acceptance and security testing are still outstanding.
Do not use real caller data.
The popup currently reveals the number of matching records that an operator
cannot access, although it does not reveal their names.

The extension uses the [EspoCRM extension template](https://github.com/espocrm/ext-template).
The compatibility target is EspoCRM 9.3 and 10; the actual LRC version is not
yet known. See [decisions](docs/DECISIONS.md) and [changelog](docs/CHANGELOG.md).
Draft guides are available for [administrators](docs/ADMIN_GUIDE.md),
[operators](docs/OPERATOR_GUIDE.md) and the [Cisco team](docs/CISCO_SETUP.md).

## Local Docker instance

Docker Compose starts an isolated EspoCRM, database, daemon and WebSocket.
Ports bind only to localhost. Run the following in this directory:

```bash
export DB_ROOT_PASSWORD="$(openssl rand -hex 24)"
export DB_PASSWORD="$(openssl rand -hex 24)"
export ESPO_ADMIN_PASSWORD="$(openssl rand -hex 24)"
docker compose -p call-connector-93 up -d
```

Keep the passwords for the life of the database volume. Visit
<http://localhost:8082> and sign in as `admin` with `ESPO_ADMIN_PASSWORD`.
Use `docker compose -p call-connector-93 logs -f espo` to check installation.
Use `docker compose -p call-connector-93 down` to stop without deleting data.
Re-export the same passwords before starting it again.

For a separate EspoCRM 10 instance, use another project and ports. Do not reuse
the 9.3 volumes for another major version:

```bash
ESPO_VERSION=10.1.1 ESPO_PORT=8084 ESPO_WEBSOCKET_PORT=8085 \
  docker compose -f compose.yaml -f compose.10.yaml -p call-connector-10 up -d
```

Keep those environment variables and both `-f` options for subsequent Compose
commands. The override uses EspoCRM 10's separate data and custom volumes.
It requires Docker Compose 2.24.4 or newer. These instances are for local
testing only, not for real call data.

## Build the extension

With Node.js 18+ and npm installed:

```bash
npm ci
npm run extension
```

The ZIP is created in `build/`. After changing extension files, rebuild and
reinstall it, or use the template's `npm run sync` with a separately configured
template development instance. Docker does not automatically sync source files.

The template's `npm run all` creates and replaces its own `site/` directory;
it does not configure this Docker instance. See the upstream template README
for its separate database and development-instance requirements. Before using
`npm run all` or `node build --install`, create an ignored `config.json` with
non-empty `database.password` and `install.adminPassword` values. Use unique,
random credentials and never commit the file.

The template's build dependencies currently report vulnerabilities in
`npm audit`. They are build-time dependencies, not included in the extension
package. Review the audit before using this toolchain in a shared environment.

## Administrator installation

Use an isolated test instance and synthetic caller data. The extension is not
production-ready.

1. Sign in as an administrator. Open **Administration > Extensions**, select
   the extension ZIP from `build/`, upload it, and confirm installation. Close
   the success dialog; EspoCRM reloads the administrator's page. An in-place
   upgrade preserves existing connector settings and jobs. Installation adds
   missing mapping fields to the User detail layout without replacing its other
   panels.
2. Under **Administration > App Secrets**, replace `CallConnectorAccessKey`
   with a random secret of at least 32 characters. Share it securely with the
   test call sender. Never put it in a URL, source file, log, or support ticket.
3. Open **Administration > Call Connector > Settings**. Configure the allowed
   source IP addresses or CIDR ranges, phone normalization and caller matching.
   An empty IP allow-list permits every source; the connector checks the direct
   connection address, which may be a proxy. Restrict machine endpoint access at
   the network layer too.
4. On each active operator's **User** form, set the Call Connector agent login
   ID, or enable username matching if the phone system sends the EspoCRM
   username. Give the operator permission to read the relevant Calls and
   Contacts. Ringing Calls are unassigned, so own-only Call access is
   insufficient for ringing popups.
5. Save the settings, enable the connector and save again. It is disabled by
   default; the endpoint returns `503` until enabled.
6. If EspoCRM uses WebSocket, restart its WebSocket service **after installing
   or upgrading the extension**, using the instructions below. It loads
   notification topics at startup; the browser reload after installation does
   not restart it. Operators with already-open sessions should refresh their
   EspoCRM pages. If WebSocket is disabled, EspoCRM uses grouped polling
   instead, normally every 15 seconds.
7. Sign in as the mapped operator and send the synthetic answered event below.
   Confirm the popup appears without refreshing the page. A successful response
   alone does not confirm delivery to the browser. Check the browser's WebSocket
   connection, service logs, operator mapping and permissions if it does not.

### Restart WebSocket

Use the method appropriate to the installation. Restart the WebSocket service,
not the database or the entire host. Service names and permissions depend on
the deployment; coordinate with its operator.

- **This repository's Docker Compose setup:** from this directory, with the
  same passwords and Compose project used to start EspoCRM:

  ```bash
  docker compose -p call-connector-93 restart websocket
  docker compose -p call-connector-93 ps websocket
  ```

  For the separate EspoCRM 10 example, keep its version and port variables,
  both Compose files and project name:

  ```bash
  ESPO_VERSION=10.1.1 ESPO_PORT=8084 ESPO_WEBSOCKET_PORT=8085 \
    docker compose -f compose.yaml -f compose.10.yaml -p call-connector-10 restart websocket
  ```

  For other Compose projects, use their actual project name, Compose files,
  environment and WebSocket service name.
- **Standalone Docker container:** replace `YOUR_WEBSOCKET_CONTAINER` with the
  actual container name:

  ```bash
  docker restart YOUR_WEBSOCKET_CONTAINER
  docker ps --filter name=YOUR_WEBSOCKET_CONTAINER
  ```

- **systemd:** if configured with EspoCRM's documented example service name:

  ```bash
  sudo systemctl restart espocrm-websocket.service
  sudo systemctl status espocrm-websocket.service
  ```

  Use the actual unit name if it differs.
- **Supervisor:** replace `YOUR_WEBSOCKET_PROGRAM` with the configured program
  name, and use the appropriate Supervisor configuration and privileges:

  ```bash
  supervisorctl restart YOUR_WEBSOCKET_PROGRAM
  supervisorctl status YOUR_WEBSOCKET_PROGRAM
  ```

- **Kubernetes:** if WebSocket runs in its own Deployment, replace the
  namespace and Deployment name with the actual values:

  ```bash
  kubectl -n YOUR_NAMESPACE rollout restart deployment/YOUR_WEBSOCKET_DEPLOYMENT
  kubectl -n YOUR_NAMESPACE rollout status deployment/YOUR_WEBSOCKET_DEPLOYMENT
  ```

  For other workload types or shared Deployments, follow the operator's
  deployment procedure instead.
- **Managed hosting or a manually started process:** ask the hosting operator
  or use the documented process manager to restart `websocket.php`. Verify it
  is running and accessible to browsers afterwards.

See the [EspoCRM WebSocket documentation](https://docs.espocrm.com/administration/websocket/)
for setup, secure connections and troubleshooting.

### Call center endpoints and test payloads

Replace `<espo-base-url>` with the configured, call-center-reachable Site URL,
including any EspoCRM path. Use HTTPS outside local testing; `localhost` is
reachable only from the same machine. The settings page also displays the
endpoint and field reference.

| Method | URL | Purpose |
| --- | --- | --- |
| POST | `<espo-base-url>/api/v1/CallConnector/event` | Receive call events. |
| GET | `<espo-base-url>/api/v1/CallConnector/lookup?number=%2B96171123456` | Look up a synthetic caller; URL-encode the number. |

For example, the local Docker base URL is `http://localhost:8082`. Send
`Content-Type: application/json` for event requests and authenticate both
endpoints with the `X-Call-Connector-Key` header containing the App Secret.
This is not an EspoCRM password or API key. If a phone system cannot send
custom headers, an event may instead include the secret as `accessKey` in the
JSON body; prefer the header and never include it in shared examples. Lookup
requires the header.

To simulate a call, POST these JSON bodies to the event endpoint in order.
Replace `operator1` with an active mapped operator, use a new unique
`externalCallId` per test call, and keep it unchanged across that call's events.

**Incoming:** creates an in-progress Call, but does not show a popup by itself.

```json
{"event":"incoming","externalCallId":"test-call-001","callerNumber":"+96171123456","source":"simulator","simulated":true}
```

**Answered:** simulates an operator answering in the phone terminal and triggers
the default popup for that operator.

```json
{"event":"answered","externalCallId":"test-call-001","callerNumber":"+96171123456","agentLoginId":"operator1","source":"simulator","simulated":true}
```

**Ended:** closes the simulated call.

```json
{"event":"ended","externalCallId":"test-call-001","source":"simulator","simulated":true}
```

Each successful event response includes `ok`, `eventId`, `callId`, `duplicate`,
`callerKnown`, `matchCount` and `warnings`. Events can also carry `espoCallId`
from an earlier response when different phone systems use different IDs.
`ringing` requires an agent login and only displays a popup when that user's
ringing-popup preference is enabled; those preference controls are not yet in
the standard Preferences layout. See the [admin guide](docs/ADMIN_GUIDE.md)
and [simulator](simulator/README.md) for further configuration and examples.

The panel reads the latest Call description before appending a note and uses
Espo's version check when the Call entity has optimistic concurrency enabled.
Without that Espo feature, simultaneous edits can overwrite each other.
Brand assets and Arabic translations are also still needed before release.

Maintenance jobs sweep stale connector-managed Calls and delete expired event
logs, including soft-deleted events. Calls created by development builds before
the managed marker was introduced are not swept. An uninstall disables the
integration and jobs while retaining Call and event data. After reinstalling an
uninstalled package, re-enable the jobs and integration deliberately.

Agent mapping fields appear on the User form. Notification preference fields
are not yet added to the standard Preferences layout. Ringing notifications
require Call-read access to an unassigned Call; own-only access is insufficient.

## Tests

The unit tests can run in the EspoCRM image without changing the host's PHP
configuration:

```bash
docker run --rm --entrypoint php -v "$PWD:/work" -w /work \
  espocrm/espocrm:10.1.1 vendor/bin/phpunit --bootstrap vendor/autoload.php
```

For integration tests, first install the current package in an isolated
instance. The tests use database transactions and roll back their fixtures.
For the EspoCRM 10 Compose project above:

```bash
docker run --rm --network call-connector-10_default \
  --volumes-from call-connector-10-espo-1 -v "$PWD:/work" -w /work \
  --entrypoint php espocrm/espocrm:10.1.1 \
  vendor/bin/phpunit --no-configuration --bootstrap tests/integration/bootstrap.php \
  --test-suffix Test.php /work/tests/integration
```
