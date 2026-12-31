# Deployment agent

The application server can only operate a host it can reach. A **ServBay**
installation on Windows, or a **shared-hosting** account that has no SSH
access, runs this agent instead: a single PHP file with no dependencies that
accepts signed requests from the application and runs its own approved
commands.

Nothing else can run on the host. The server never sends a command line — only
an operation name from a fixed list — and every step is executed as an argv
array without a shell, so no parameter can become a second command. The
operation list mirrors `App\Services\Deployment\ApprovedOperations` in the
application; keep the two in step when either changes.

## Requirements

| Tool | Needed for |
| --- | --- |
| PHP 8.1+ with `proc_open` enabled | the agent itself |
| Git | synchronisation and repository status |
| Node.js 20+ and npm | frontend install and build |
| Composer and PHP CLI | backend install, validation and boot check |

A host without Node can still synchronise and build the backend; the frontend
steps report the missing tool instead of pretending to succeed.

## Install on ServBay (Windows)

1. Copy this folder to the machine, for example
   `C:\ServBay\deploy-agent`.
2. Copy `config.example.php` to `agent.config.php` and fill in `secret`,
   `project_dir` and `repository_url`. The project directory is the checkout
   that should be updated, for example `C:/ServBay/www/special-delicacies`.
3. Generate the secret and keep it for step 6:
   ```
   php -r "echo bin2hex(random_bytes(32));"
   ```
4. Start the agent. Choose one:
   - **Built-in server** (quickest): `php -S 0.0.0.0:9443 agent.php`
   - **IIS / nginx via ServBay**: publish the folder with HTTPS, route `/run`
     and `/health` to `agent.php`, and make sure `X-Deployment-Timestamp` and
     `X-Deployment-Signature` request headers reach PHP.
5. Open `https://<host>:9443/health` and confirm it answers
   `{"ok":true,...}`. It reports no secret and no directory listing.
6. In the application: **Settings → Deployment Settings → Environments → Add
   environment**, agent **Signed HTTPS agent**, URL `https://<host>:9443`,
   project directory as configured above, and paste the secret into **Agent
   secret**. Save, then press **Test**.

### Serving it on Windows

The built-in server is fine for a workstation behind a firewall. To keep it
running, register it as a scheduled task at logon:

```
schtasks /create /tn "Special Delicacies deployment agent" /sc onlogon ^
  /tr "php -S 0.0.0.0:9443 C:\ServBay\deploy-agent\agent.php"
```

Terminate TLS in front of it (ServBay's nginx or IIS). The application refuses
a plain `http://` address for any host other than loopback, because the shared
secret travels in the signature of every request.

## Install on shared hosting

1. Upload this folder **outside the public web root**, or protect it with the
   host's directory password. Keep `agent.config.php` unreadable from the web.
2. Set `project_dir` to the account's checkout of the repository.
3. Point a subdomain (for example `deploy.example.com`) at the folder over
   HTTPS and route `/run` and `/health` to `agent.php`. On cPanel use "Setup
   Node.js App" only if you need Node for the frontend build; PHP alone is
   enough for synchronisation and backend builds.
4. Verify `https://deploy.example.com/health`, then register the environment as
   above. Shared hosting that kills long requests will time out the frontend
   install; build the frontend on the workstation and sync instead.

## Security

- Every request must carry `X-Deployment-Timestamp` and
  `X-Deployment-Signature` = HMAC-SHA256 of `<timestamp>.<body>` with the shared
  secret. Requests outside a five-minute window are refused.
- Only the operations in `OPERATIONS` can run; the parameters the application
  may send are `branch`, `url`, `package_manager`, `build_dir`, `locked` and
  `label`, and the branch and URL are validated again here.
- The agent never returns environment files, tokens or credentials. Output is
  truncated before it is returned.
- Rotate the secret by editing `agent.config.php` and pasting the new value into
  the environment in Deployment Settings; the old value stops working
  immediately.

## Troubleshooting

| Symptom | Cause |
| --- | --- |
| `401 The request signature is not valid` | The secret in the environment does not match `agent.config.php`. |
| `401 The request timestamp is outside the allowed window` | The two hosts' clocks differ by more than five minutes. |
| `The command could not be started: node …` | Node.js is not installed or not on the PHP process's `PATH`. |
| `probe` fails on `worktree` | `project_dir` is not a git checkout, or the path is wrong for the user running PHP. |
| Test passes but the build fails | The host has the agent but lacks the toolchain; the failing step names the missing command. |
