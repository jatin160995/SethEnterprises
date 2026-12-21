# Hosting on an Oracle Cloud "Always Free" VM

The app runs on one small Ubuntu VM: PHP-FPM, Caddy (automatic HTTPS) and SQLite.
There's no separate database server and nothing to pay for while you stay inside Oracle's Always Free limits.

Time needed: about 30 minutes, most of it in the Oracle console.

---

## 1. Create the Oracle Cloud account

1. Sign up at <https://www.oracle.com/cloud/free/>.
2. A card is needed to verify identity; Always Free resources are not charged.
3. **Home region:** pick one close to the shop (for example *India West (Mumbai)* or *India South (Hyderabad)*).
   It cannot be changed later, and Always Free VMs can only be created in the home region.

## 2. Create the VM

Console → **Compute → Instances → Create instance**

| Setting | Choose |
|---|---|
| Name | `seth-panel` |
| Image | **Canonical Ubuntu 24.04** (or newer). Not "Oracle Linux". |
| Shape | **Ampere → VM.Standard.A1.Flex**, 1 OCPU, 6 GB memory. If it says *out of capacity*, try another availability domain, try again later, or use **AMD → VM.Standard.E2.1.Micro** (1 GB, also free; the script adds swap). |
| Networking | *Create new virtual cloud network* + *Create new public subnet*; **Assign a public IPv4 address: Yes** |
| SSH keys | *Generate a key pair for me* → **Save private key** (keep this file safe), or upload your own public key (`~/.ssh/id_ed25519.pub`) |
| Boot volume | Default size is fine |

Click **Create** and wait until the state is **Running**. Copy the **Public IP address**.

> Always Free limits change from time to time (Oracle reportedly lowered the A1 allowance in 2026).
> 1 OCPU and 6 GB is well inside them, and is plenty for this app. Check the current numbers on
> [Oracle's Always Free page](https://docs.oracle.com/iaas/Content/FreeTier/resourceref.htm).

## 3. Open ports 80 and 443 in Oracle's network

The VM is behind Oracle's own firewall, which allows only SSH by default.

Instance page → **Primary VNIC → Subnet** → **Security** (or *Security Lists*) → **Default Security List** →
**Add Ingress Rules**, add two rules:

| Source CIDR | IP protocol | Destination port |
|---|---|---|
| `0.0.0.0/0` | TCP | `80` |
| `0.0.0.0/0` | TCP | `443` |

(The setup script opens the same ports inside the VM.)

## 4. (Optional) Use your own domain

The script works without a domain by using a free address like `140-238-1-2.sslip.io`, which points to your IP.
For a nicer address (e.g. `prices.yourshop.in`), add a DNS **A record** for it pointing to the VM's public IP
**before** running the script, and type that address when the script asks.

## 5. Connect and run the setup script

From your Mac's Terminal (replace the key file and IP):

```bash
chmod 600 ~/Downloads/ssh-key-*.key
ssh -i ~/Downloads/ssh-key-*.key ubuntu@YOUR_PUBLIC_IP
```

On the VM:

```bash
curl -fsSLO https://raw.githubusercontent.com/jatin160995/SethEnterprises/main/deploy/oracle/setup.sh
bash setup.sh
```

It asks four questions (website address, owner email, first staff email, sample products yes/no) and
takes 5–10 minutes. **At the end it prints the owner and staff passwords once: save them.**
When it says *Done!*, open the address shown and sign in.

## 6. After the first login

- **Setup → Categories:** create the real categories and parameters (or edit the samples).
- **Setup → Team logins:** add staff accounts, change passwords.
- Products: add them one by one, or **Excel → Download blank import sheet**, fill it, and import.

## Updating after code changes

Push to GitHub, then on the VM:

```bash
bash /var/www/seth/deploy/oracle/update.sh
```

It backs up the database, shows a short maintenance page, pulls the code, runs migrations and clears caches.
Logins, products and `.env` are kept.

If you change `/var/www/seth/.env` by hand, apply it with:

```bash
cd /var/www/seth && sudo -u www-data HOME=/var/lib/seth-home php artisan optimize
```

## Backups

- Every night at 02:15 (server time, UTC by default) the database is copied to `/var/backups/seth/`.
  Copies are kept for 14 days. `update.sh` also takes a backup before every update.
- **Those copies are on the same VM.** Copy one to your Mac now and then:

  ```bash
  scp -i ~/Downloads/ssh-key-*.key "ubuntu@YOUR_PUBLIC_IP:/var/backups/seth/db-*.sqlite" ~/Documents/seth-backups/
  ```

- To restore: stop the site, copy a backup over the database, start it again:

  ```bash
  sudo systemctl stop caddy
  sudo -u www-data cp /var/backups/seth/db-2026-12-20.sqlite /var/www/seth/database/database.sqlite
  sudo systemctl start caddy
  ```

## Keeping it free and running

- **Idle VMs can be reclaimed.** Oracle may stop an Always Free VM whose CPU stays very low for 7 days, which a quiet
  shop panel will. Upgrading the account to **Pay As You Go** is the usual way to avoid this. Always Free
  resources stay free on it. If you do, set a **budget alert** (Billing → Budgets, e.g. ₹100) so any accidental
  paid resource is noticed immediately.
- Only create resources marked **Always Free-eligible** in the console.
- Ubuntu installs security updates automatically. Reboot now and then: `sudo reboot`.

## Troubleshooting

| Problem | Check |
|---|---|
| Site does not open / HTTPS error | Step 3 security list rules; `sudo journalctl -u caddy -n 50 --no-pager`; then `sudo systemctl restart caddy` |
| "502 Bad Gateway" | `sudo systemctl status php*-fpm` |
| Error page inside the app | `sudo tail -n 50 /var/www/seth/storage/logs/laravel.log` |
| Forgot the owner password | `cd /var/www/seth && sudo -u www-data HOME=/var/lib/seth-home php artisan tinker --execute '$p=Str::password(16,symbols:false); $u=App\Models\User::where("role","owner")->first(); $u->password=$p; $u->save(); echo "New owner password: $p\n";'` |
| SSH stopped working | Use the console's **Cloud Shell / Console connection**, then check `sudo iptables -L INPUT -n` |

## What the setup script changes on the VM

- Adds a 2 GB swap file if the VM has none.
- Installs from Ubuntu's repositories: PHP-FPM + extensions, Caddy, SQLite, Composer, iptables-persistent.
- Opens TCP 80/443 in the VM's iptables firewall (saved across reboots).
- Puts the app in `/var/www/seth`, owned by `www-data` (the user PHP runs as); `.env` is readable by it only.
- Writes `/etc/caddy/Caddyfile`, a PHP settings file (20 MB uploads) and `/etc/cron.d/seth-backup`.
