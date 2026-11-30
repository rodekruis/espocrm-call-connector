# Call simulator

These requests are for an isolated test instance with synthetic data. Enable
the integration and set a known test AppSecret first. The extension is still
under development and must not be used in production.

Once available, set `ESPO_URL` and `CC_KEY` in your shell. `CC_KEY` is a test
secret; do not put it in a repository or a shared terminal recording. The
script requires `curl` and `jq`:

```bash
./simulate-call.sh answered --caller "03123456" --agent operator1
./simulate-call.sh transfer --caller "03123456" --agent operator1 --agent2 operator2
./simulate-call.sh body-key --caller "01234567" --agent operator2
./simulate-call.sh withheld --agent operator1
./simulate-call.sh duplicate --caller "03123456" --agent operator1
./simulate-call.sh unknown-agent --caller "03123456"
./simulate-call.sh burst --count 20 --agent operator1
```

Each scenario sends `answered` then `ended`; `transfer` sends another answer
for the second agent and `duplicate` retries the first answer. `body-key`
tests the alternative body authentication only; it does not establish that
a Cisco desktop workflow can safely store the key.

Events are marked as simulated. The default delay is three seconds; use
`--delay 0` for faster tests. The burst scenario sends calls concurrently
with withheld numbers to avoid fallback correlation between unrelated calls.
It reports client-observed p95 request time, including network and client
overhead; this is not a server-only benchmark.

To assert the final Call status and assignment through the standard Espo
record API, set `ESPO_ADMIN_API_KEY` to a test-only API key with read access
to Calls and Users
and run `./verify.sh`. Set `AGENT` and `AGENT2` if the test users have other
login names. This script creates simulated records; use it only on a test
instance.

`call.http` offers individual requests for VS Code REST Client. Copy it to
`call.local.http`, which is ignored by Git, and replace the key and unique
external ID in that local copy. Never commit real credentials.
