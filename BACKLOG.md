# Backlog

Tick an item when it is merged-ready: code, tests and UI all in place. When only part of an
item is done, split it so the boxes stay honest.

## Deployments

- [x] **Health check after a deploy.** Optional per site. Requests a page once the release is live and fails the deploy if it keeps returning errors.
- [x] **Automatic rollback.** Optional per site, needs the health check. Puts the previous release back when the check fails.
  - [ ] Docker sites. Releases share one image tag, so there is no earlier image to return to; needs a tag per release.
- [x] **Deploy a specific commit or tag, or redeploy an older commit.** From Deploy now, the Redeploy button, the API or `deploy:trigger`.
- [ ] **Org-wide Deployments page, and live updates on the deployments list.** The list currently needs a refresh.

## Notifications

- [x] **Email** for deploys that succeed or fail, and for rollbacks. The pipeline "Notify" stage now sends too.
- [ ] **Slack**
- [ ] **Discord**
- [ ] **Webhook**

## Pipelines

- [ ] **Run history and a manual "Run pipeline".** There is no way to list or start runs.

## Sites

- [x] **Change a site's domain or aliases after it is created, plus redirects.** Domain redirects and exact-path redirects.
  - [ ] Try it once on a disposable server with real DNS. nginx accepts the generated config, but certbot, DNS and SSH were only faked.
- [x] **Maintenance mode on/off** for every runtime, done in nginx, with a message and a preview link.
- [ ] **PHP settings** (php.ini, PHP-FPM pool).
- [ ] **Password protection for staging sites.**
- [ ] **Uptime monitoring and alerts.** Nothing checks that sites stay reachable between deploys. Alerts can go through notification channels.

## Servers

- [x] **Database management:** create databases and users, scheduled backups to S3-compatible storage, and restore.
  - [ ] Try it once end to end on a disposable Ubuntu server with a real bucket. The scripts pass against PostgreSQL 16 and MySQL 8.4, but without `sudo`, SSH or S3.
  - [ ] Backups larger than 5 GB (needs multipart uploads).
- [ ] **Firewall rules.**
- [ ] **Team SSH key management.**
