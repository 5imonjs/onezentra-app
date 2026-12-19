# Infrastructure rules (production VPS, DNS, SSH)

- Production app server is `187.77.121.102` (Hostinger VPS, `srv2045320.hstgr.cloud`):
  nginx + PHP-FPM 8.5 + MariaDB + Redis, all bound to localhost except 80/443.
- SSH access: `ssh onezentra-vps` (alias in `~/.ssh/config`, user `root`, key
  `~/.ssh/onezentra_deploy`). `185.232.14.243:65002` is a dead Hostinger shared
  host — its key is no longer accepted; do not point deploy runbooks there.
- `onezentra.sbs` and `api.onezentra.sbs` must resolve to exactly **one** A record
  (`187.77.121.102`) **and one AAAA record** (`2a02:4780:59:2284::1`). Leftover
  records from the old Hostinger shared hosting (`45.130.228.9` IPv4,
  `2a02:4780:3:1615:0:1ff9:9a8e:2` IPv6) point to a LiteSpeed node that answers
  HTTP 403 and rejects TLS SNI — they cause intermittent `000`/TLS failures, and
  because modern clients prefer IPv6 the AAAA leak is the more damaging one.
  After DNS edits, verify with
  `for r in 8.8.8.8 1.1.1.1; do dig @$r +short onezentra.sbs; dig @$r +short onezentra.sbs AAAA; done`.
- Every TLS `server` block in nginx must listen on both stacks
  (`listen 443 ssl;` **and** `listen [::]:443 ssl;`). Missing the IPv6 listen
  makes IPv6 traffic fall into another vhost's socket and get the wrong cert
  (hostname mismatch) even though IPv4 works.
- DNS zone TTLs differ per record: `@`/`api` A+AAAA = 1800s, `www` A = 14400s.
  Changing only the apex leaves `www` stale for up to 4 hours.
- SSH is key-only (`PasswordAuthentication no`, `PermitRootLogin prohibit-password`,
  `MaxAuthTries 3`) via `/etc/ssh/sshd_config.d/99-onezentra-hardening.conf`; the
  `50-cloud-init.conf` drop-in is the file that actually won before this fix, so
  edit there if password auth ever comes back. `cloud-init` is pinned off via
  `/etc/cloud/cloud.cfg.d/99-onezentra-ssh.cfg` (`ssh_pwauth: false`).
- Uptime/DNS guard: OpenCode automation `aut_27964379d001IDrqhUPXTStVxk`
  ("ONEZENTRA: DNS & uptime guard (5m)") runs every 5 minutes, checks A/AAAA via
  Cloudflare DoH and probes `api.onezentra.sbs/up`, apex, and `www`. DNS drift
  alerts immediately; HTTP failures need 2 consecutive runs; re-alert at most
  hourly; sends a recovery message. Manage with `automation.list/pause/resume/delete`.
  Note: HTTP probes use the OS resolver, so a stale local cache can look like an
  outage — DNS is checked over DoH precisely to avoid that.
- `fail2ban` jail `sshd` (2h ban, 4 retries) and `ufw limit 22/tcp` are enabled.
  Ubuntu 24.04 uses `ssh.socket` — check `systemctl is-enabled ssh.socket`, not
  `ssh.service`, when auditing boot persistence.
