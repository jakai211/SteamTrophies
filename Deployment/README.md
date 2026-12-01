# SteamTrophies deployment

Merge these four folders into the matching folders in a local copy of `test_jakai`. The empty `Deployment/bundle.sh` and `Deployment/deploy.sh` placeholders are superseded by the scripts in each role folder.

| Repo folder | Runs on | Files |
| --- | --- | --- |
| `Deployment/` | Deployment VM | Processor, MySQL schema, database config example |
| `Steamweb/deployment/` | Steamweb VMs | Bundle and deploy scripts, client, config examples |
| `Backend/deployment/` | Backend VMs | Same scripts with Backend settings example |
| `DMZ/deployment/` | DMZ VMs | Same scripts with DMZ settings example |

## Set up

1. On Deployment, import `schema.sql`. Copy `bundleDB.ini.example` to `bundleDB.ini` and fill in your local MySQL login. Run `php deployProcessor.php` from the Deployment directory. Use PHP CLI with AMQP and PDO MySQL.
2. Use the existing `Deployment/deployRabbitMQ.ini` as the format for the dedicated Deployment broker. Pre-create its vhost, exchange and request queue. Give the participating machines access to that route and its reply queues. The existing Rabbit library binds a request queue and creates a reply queue for each client, so both permissions are needed. Point each target's `deployRabbitMQ.ini` at this broker. Keep the existing app broker connections and cluster firewall rules in place.
3. On each target, copy the contents of its repo `deployment/` folder to a private directory outside the application directory and Apache document root. Make the VM's existing `path.inc`, `get_host_info.inc`, `rabbitMQLib.inc` and `host.ini` available there by copying them or linking to them. If the app's `local.ini` supplies a library path, make that file available there too. Deployment has copies of the same three Rabbit includes and an empty `host.ini`.
4. Copy `deploy-settings.ini.example` to `deploy-settings.ini`. Set `app_dir` to the existing app folder for this role. Use the real systemd unit names for that VM, separated by spaces. Use an empty `services` value if there are no units to restart. The installer synchronizes the whole app directory, so pick the dedicated role directory and add any extra VM-local files to `bundle-excludes.txt` first. On Linux, make both shell scripts executable with `chmod +x bundle.sh deploy.sh`. Targets need Bash, GNU tar, rsync, flock, timeout, and PHP CLI with AMQP.

## Bundle, QA, deploy and roll back

- From a source Steamweb VM, run `./bundle.sh SteamWeb minor`. Deployment assigns a version for Steamweb, saves the archive in `Releases`, and logs it as `pending`. The current transport supports compressed bundles up to 8 MiB. Keep the command's retry ID if a send times out.
- On the QA Steamweb VM, run `./deploy.sh SteamWeb 0.1.0` using the version returned from the upload. The installer verifies SHA-256, updates the role's files and restarts the configured units. Check the site on the existing Apache domain and exercise a feature that uses Backend or DMZ. The Apache virtual host stays in its normal system directory.
- Record the test in MySQL on Deployment. Use `failed` if QA fails, and repeat for the other tested role versions. Deploy the same passed versions on Release and Production. QA status is recorded for review and version selection is manual.

```sql
USE steamtrophies_deployment;
UPDATE bundles SET status = 'passed' WHERE vm_name = 'Steamweb' AND version = '0.1.0';
```

Run `./deploy.sh SteamWeb 0.0.1` with an earlier stored version to roll back the app files. The installer also attempts to restore the previous files if synchronization or service restart fails. App database data and system files are outside this install.
