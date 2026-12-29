#!/bin/sh
# The tests split $panel into options on purpose.
# shellcheck disable=SC2086
# Tests for install.sh. They run only the checks, with fake system files, so they do not
# change the system. Run: sh install/test.sh
set -u

HERE=$(cd "$(dirname "$0")" && pwd)
WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT
PASS=0
FAIL=0

# A release copy of the script, with a version and a key.
sed -e 's/__CF_VERSION__/0.1.0/' -e 's/__GVISOR_VERSION__/20261019.0/' -e 's#__CF_REGISTRY__#ghcr.io/itbm-labs#' \
	-e "s/__GVISOR_SHA512_X86_64__/$(printf '%0128d' 1)/" -e "s/__GVISOR_SHA512_AARCH64__/$(printf '%0128d' 2)/" \
	-e "s/__COSIGN_PUBLIC_KEY__/-----BEGIN PUBLIC KEY-----/" "$HERE/install.sh" >"$WORK/install.sh"

# fake makes a fake system: an OS, a CPU architecture, and the root user.
fake() {
	root="$WORK/root-$1-$2"
	mkdir -p "$root/etc" "$root/run/systemd/system" "$root/sys/fs/cgroup" "$root/proc" "$root/bin"
	printf 'ID=%s\nVERSION_ID="%s"\n' "$1" "$2" >"$root/etc/os-release"
	: >"$root/sys/fs/cgroup/cgroup.controllers"
	printf 'MemTotal:        4000000 kB\n' >"$root/proc/meminfo"
	printf '#!/bin/sh\necho %s\n' "${3:-x86_64}" >"$root/bin/uname"
	printf '#!/bin/sh\necho 0\n' >"$root/bin/id"
	printf '#!/bin/sh\necho %s\n' "${4:-localhost}" >"$root/bin/hostname"
	# The check of the connection to the panel: only panel.example.com answers.
	printf '#!/bin/sh\ncase "$*" in *https://panel.example.com/) exit 0 ;; *) exit 7 ;; esac\n' >"$root/bin/curl"
	chmod +x "$root/bin/uname" "$root/bin/id" "$root/bin/hostname" "$root/bin/curl"
	printf '%s' "$root"
}

# expect runs the checks and compares the exit status and a part of the output.
expect() {
	name=$1 want_status=$2 want_text=$3 root=$4
	shift 4
	out=$(CF_TEST_ROOT="$root" PATH="$root/bin:$PATH" sh "$WORK/install.sh" --check "$@" 2>&1)
	status=$?
	if [ "$status" -eq "$want_status" ] && printf '%s' "$out" | grep -qF -- "$want_text"; then
		PASS=$((PASS + 1))
	else
		FAIL=$((FAIL + 1))
		printf 'FAIL: %s (status %s, want %s)\n%s\n\n' "$name" "$status" "$want_status" "$out"
	fi
}

panel="--domain panel.example.com --email admin@example.com"

expect "Debian 13 passes" 0 "All checks passed." "$(fake debian 13)" $panel
expect "Ubuntu 26.04 on ARM64 passes" 0 "All checks passed." "$(fake ubuntu 26.04 aarch64)" $panel
expect "join mode passes" 0 "All checks passed." "$(fake debian 13)" --join cfj_abc --panel https://panel.example.com
expect "Debian 12 stops" 1 "Cloudfactory operates only on Debian 13 and Ubuntu 26.04 LTS" "$(fake debian 12)" $panel
expect "Ubuntu 24.04 stops" 1 "this operating system is ubuntu 24.04" "$(fake ubuntu 24.04)" $panel
expect "Rocky Linux stops" 1 "this operating system is rocky 9" "$(fake rocky 9)" $panel
expect "32-bit ARM stops" 1 "the CPU architecture armv7l is not supported" "$(fake debian 13 armv7l)" $panel
expect "no change after a failed check" 1 "The script did not change the system." "$(fake debian 12)" $panel
expect "join needs https" 1 "--join needs --panel with an https:// address." "$(fake debian 13)" --join cfj_abc --panel http://panel.example.com
expect "join stops when the panel does not answer" 1 "this server cannot connect to the panel at https://panel.example.net. Make sure that the address is correct" "$(fake debian 13)" --join cfj_abc --panel https://panel.example.net
expect "join stops for a panel on localhost" 1 "This address is a name for the computer itself" "$(fake debian 13)" --join cfj_abc --panel https://panel.localhost
expect "join stops for a panel on localhost with a port" 1 "This address is a name for the computer itself" "$(fake debian 13)" --join cfj_abc --panel https://panel.localhost:8443
expect "join stops before a change of the system" 1 "The script did not change the system." "$(fake debian 13)" --join cfj_abc --panel https://panel.example.net
expect "panel needs a domain" 1 "Give the domain of the panel with --domain" "$(fake debian 13)" --email admin@example.com
expect "no options: the host name is the domain" 0 "All checks passed." "$(fake debian 13 x86_64 panel.example.com)"
expect "option needs a value" 1 "the option --join needs a value." "$(fake debian 13)" --join
expect "unknown option" 1 "unknown option: --force" "$(fake debian 13)" --force

# A new panel gets a certificate from its own CA, so a local domain works.
expect "panel.localhost passes" 0 "All checks passed." "$(fake debian 13)" --domain panel.localhost --email admin@example.com
expect "localhost passes" 0 "All checks passed." "$(fake debian 13)" --domain localhost --email admin@example.com
expect "localhost needs an email address" 1 "give the email address of the first administrator with --email." "$(fake debian 13)" --domain localhost
expect "Let's Encrypt for a public domain passes" 0 "All checks passed." "$(fake debian 13)" $panel --certificate letsencrypt
expect "the internal CA passes" 0 "All checks passed." "$(fake debian 13)" --domain panel.localhost --email admin@example.com --certificate internal
for local in panel.localhost localhost panel.internal panel.test; do
	expect "Let's Encrypt for $local stops" 1 "Use --certificate internal for $local." "$(fake debian 13)" --domain "$local" --email admin@example.com --certificate letsencrypt
done
expect "an unknown certificate method stops" 1 "--certificate must be internal or letsencrypt." "$(fake debian 13)" $panel --certificate zerossl
expect "--certificate is not for --join" 1 "--certificate is only for a new panel" "$(fake debian 13)" --join cfj_abc --panel https://panel.example.com --certificate internal
pin=$(printf '%064d' 7)
expect "join with the fingerprint of the panel CA passes" 0 "All checks passed." "$(fake debian 13)" --join cfj_abc --panel https://panel.example.com --panel-ca-sha256 "$pin"
expect "a short fingerprint of the panel CA stops" 1 "--panel-ca-sha256 needs the SHA-256 fingerprint" "$(fake debian 13)" --join cfj_abc --panel https://panel.example.com --panel-ca-sha256 abc123
expect "a fingerprint of the panel CA that is not hex stops" 1 "--panel-ca-sha256 needs the SHA-256 fingerprint" "$(fake debian 13)" --join cfj_abc --panel https://panel.example.com --panel-ca-sha256 "$(printf '%063dz' 7)"
expect "--panel-ca-sha256 is only for --join" 1 "--panel-ca-sha256 is only for --join." "$(fake debian 13)" $panel --panel-ca-sha256 "$pin"
# shellcheck disable=SC2016 # The patterns are text of the script, not variables of this test.
if grep -q -- '--panel-ca-sha256 "$PANEL_CA_PIN"' "$HERE/install.sh" && grep -q -- '--certificate "$CERTIFICATE"' "$HERE/install.sh" &&
	grep -q 'caPin := fs.String("panel-ca-sha256"' "$HERE/../agent/cmd/cf-agent/main.go"; then
	PASS=$((PASS + 1))
else
	FAIL=$((FAIL + 1))
	echo 'FAIL: the agent does not get the fingerprint of the panel CA or the certificate method'
fi

expect "an unsigned registry is permitted" 0 "All checks passed." "$(fake debian 13)" $panel --allow-unsigned docker.io --allow-unsigned quay.io
expect "the release registry must stay signed" 1 "--allow-unsigned ghcr.io/itbm-labs is not permitted." "$(fake debian 13)" $panel --allow-unsigned ghcr.io/itbm-labs
expect "a registry name is checked" 1 'is not permitted.' "$(fake debian 13)" $panel --allow-unsigned 'docker.io"'

# CF-16: the script has a pinned gVisor checksum and does not download it.
sed 's/^GVISOR_SHA512_X86_64=.*/GVISOR_SHA512_X86_64='"'"'__GVISOR_SHA512_X86_64__'"'"'/' "$WORK/install.sh" >"$WORK/nosum.sh"
out=$(CF_TEST_ROOT="$(fake debian 13)" PATH="$WORK/root-debian-13/bin:$PATH" sh "$WORK/nosum.sh" --check $panel 2>&1)
if printf '%s' "$out" | grep -qF "this script has no gVisor checksum"; then PASS=$((PASS + 1)); else FAIL=$((FAIL + 1)); printf 'FAIL: no gVisor checksum\n%s\n' "$out"; fi
if grep -q 'gvisor.tar.bz2.sha512"' "$HERE/install.sh" && ! grep -q '^download .*\.sha512' "$HERE/install.sh"; then PASS=$((PASS + 1)); else FAIL=$((FAIL + 1)); echo 'FAIL: the checksum is downloaded'; fi

# CF-11: the signature policy refuses unknown images, is valid JSON, and keeps third-party pack
# signing rules under $CF_ETC/packs/ across re-runs.
policy() {
	rm -f "$WORK/policy.json" "$WORK/policy.json.new"
	if [ -n "${2:-}" ]; then
		printf '%s\n' "$2" >"$WORK/policy.json"
	fi
	{
		# shellcheck disable=SC2016 # $1 expands in policy.sh.
		echo 'set -eu; CF_ETC=/etc/cloudfactory; REGISTRY=ghcr.io/itbm-labs; UNSIGNED_REGISTRIES="$1"'
		sed -n '/^unsigned=""/,/^mv \/etc\/containers\/policy\.json\.new \/etc\/containers\/policy\.json$/p' "$HERE/install.sh" | sed "s#/etc/containers/policy.json#$WORK/policy.json#g"
	} >"$WORK/policy.sh"
	sh "$WORK/policy.sh" "$1" && python3 -c 'import json,sys; p=json.load(open(sys.argv[1])); print(p["default"][0]["type"], sorted(p["transports"]["docker"]))' "$WORK/policy.json"
}
for case in "|reject ['ghcr.io/itbm-labs']" "docker.io|reject ['docker.io', 'ghcr.io/itbm-labs']"; do
	got=$(policy "${case%%|*}" 2>&1)
	if [ "$got" = "${case#*|}" ]; then PASS=$((PASS + 1)); else FAIL=$((FAIL + 1)); printf 'FAIL: policy %s: %s\n' "${case%%|*}" "$got"; fi
done
existing_policy='{"default":[{"type":"reject"}],"transports":{"docker":{"docker.io":[{"type":"insecureAcceptAnything"}],"ghcr.io/vendor/cf-mysql":[{"type":"sigstoreSigned","keyPath":"/etc/cloudfactory/packs/mysql/cosign.pub","signedIdentity":{"type":"matchRepository"}}]}}}'
got=$(policy "" "$existing_policy" 2>&1)
if [ "$got" = "reject ['ghcr.io/itbm-labs', 'ghcr.io/vendor/cf-mysql']" ]; then PASS=$((PASS + 1)); else FAIL=$((FAIL + 1)); printf 'FAIL: policy preserves pack scope: %s\n' "$got"; fi

# The policy of the images of the customers accepts only images from a registry and the OCI
# archives of the image builds, and the agent uses the same file.
# shellcheck disable=SC2016 # The pattern is text of the script, not a variable of this test.
sed -n '/^cat >"$CF_ETC\/container-images-policy.json"/,/^POLICY$/p' "$HERE/install.sh" | sed '1d;$d' >"$WORK/container-policy.json"
got=$(python3 -c 'import json,sys; p=json.load(open(sys.argv[1])); print(p["default"][0]["type"], list(p["transports"]), p["transports"]["docker"][""][0]["type"], p["transports"]["oci-archive"][""][0]["type"])' "$WORK/container-policy.json" 2>&1)
if [ "$got" = "reject ['docker', 'oci-archive'] insecureAcceptAnything insecureAcceptAnything" ]; then PASS=$((PASS + 1)); else FAIL=$((FAIL + 1)); printf 'FAIL: the policy of the images of the customers: %s\n' "$got"; fi
if grep -q 'DefaultContainerImagePolicy = "/etc/cloudfactory/container-images-policy.json"' "$HERE/../agent/internal/actions/containerimages.go"; then PASS=$((PASS + 1)); else FAIL=$((FAIL + 1)); echo 'FAIL: the agent uses a different policy for the images of the customers'; fi

# The shared image store: only root writes it, and only the website users can read it.
if grep -q '^install -d -o root -g cf-sites -m 0750 /var/lib/cloudfactory-images$' "$HERE/install.sh" && grep -q 'fuse-overlayfs' "$HERE/install.sh"; then PASS=$((PASS + 1)); else FAIL=$((FAIL + 1)); echo 'FAIL: the shared image store'; fi
if grep -q 'DefaultRoot = "/var/lib/cloudfactory-images"' "$HERE/../agent/internal/images/images.go"; then PASS=$((PASS + 1)); else FAIL=$((FAIL + 1)); echo 'FAIL: the agent uses a different image store'; fi

# Spec section 10: SFTP for the websites is the container cf-sftp on its own port. The script
# does not change the SSH service of the host, and the agent finds the firewall rule by its comment.
expect "a different SFTP port" 0 "All checks passed." "$(fake debian 13)" $panel --sftp-port 2222
for bad in 22 7443 8443 18500 19025 19026 19027 19028 19432 19443 19514 19515 25000 65536 99999999999999999999 abc 0; do
	expect "SFTP port $bad stops" 1 "--sftp-port $bad" "$(fake debian 13)" $panel --sftp-port "$bad"
done
for bad in 0 022 65536 99999999999999999999 '*'; do
	expect "SSH port $bad stops" 1 "--ssh-port $bad is not a port number." "$(fake debian 13)" $panel --ssh-port "$bad"
done
# Audit B2: "cf-agent join" accepts http only for a loopback address. The agent on the panel
# server gets the HTTPS port of the API and the fingerprint of the panel certificate.
# shellcheck disable=SC2016 # The patterns are text of the script, not variables of this test.
if grep -q 'PANEL_URL="https://$SERVICE_ADDRESS:19443"' "$HERE/install.sh" && ! grep -q 'PANEL_URL="http://' "$HERE/install.sh" &&
	grep -q -- '--panel-certificate-sha256 "$PANEL_PIN"' "$HERE/install.sh"; then
	PASS=$((PASS + 1))
else
	FAIL=$((FAIL + 1))
	echo 'FAIL: the agent on the panel server does not get an HTTPS address with the panel certificate'
fi
# Audit B4: the panel keeps its data in PostgreSQL on port 19432 of the service address. The
# firewall lets only root and the user of the panel connect, and the rule for the edge proxy
# does not open the port for the edge proxy.
# shellcheck disable=SC2016 # The patterns are text of the script, not variables of this test.
if grep -q 'ip daddr $SERVICE_ADDRESS tcp dport 19432 meta skuid != { 0, $panel_uid } reject with tcp reset' "$HERE/install.sh" &&
	grep -q 'tcp dport != 19432 meta skuid != { 0, $edge_uid } reject with tcp reset' "$HERE/install.sh" &&
	grep -q 'PanelDatabasePort = 19432' "$HERE/../agent/internal/quadlet/quadlet.go"; then
	PASS=$((PASS + 1))
else
	FAIL=$((FAIL + 1))
	echo 'FAIL: the firewall rule of the panel database'
fi
# Second audit, the privilege boundary: the worker of the agent is the user cf-agent, with no
# home directory and no shell. The firewall has no rule for that user: the worker connects to
# the service address and to the database servers only through the root part of the agent.
if grep -q 'useradd --system --user-group --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin cf-agent' "$HERE/install.sh" &&
	grep -q 'AgentUser = "cf-agent"' "$HERE/../agent/internal/host/host.go" &&
	! sed -n '/^firewall_rules() {/,/^}/p' "$HERE/install.sh" | grep -Eq 'id -u cf-agent|agent_uid'; then
	PASS=$((PASS + 1))
else
	FAIL=$((FAIL + 1))
	echo 'FAIL: the user of the worker of the agent'
fi
# Each database server has its own Unix user, which the agent makes. The script makes no Unix
# user for the databases. Root owns the directory of the database servers.
if ! grep -Eq '(useradd|for user in) .*cf-db' "$HERE/install.sh" &&
	grep -qxF 'install -d -o root -g root -m 0711 /var/lib/cf-db' "$HERE/install.sh" &&
	grep -q 'return "/var/lib/cf-db"' "$HERE/../agent/internal/actions/dbservice.go"; then
	PASS=$((PASS + 1))
else
	FAIL=$((FAIL + 1))
	echo 'FAIL: the directory of the database servers'
fi
if ! grep -Eq 'sshd_config|sshd -t|reload_ssh|systemctl (reload|restart) ssh' "$HERE/install.sh"; then PASS=$((PASS + 1)); else FAIL=$((FAIL + 1)); echo 'FAIL: the script changes the SSH service of the host'; fi
# shellcheck disable=SC2016 # The pattern finds the text $SFTP_PORT in the script.
if grep -q '^    tcp dport \$SFTP_PORT accept # cloudfactory-sftp$' "$HERE/install.sh" && grep -q 'sftpRuleMarker = "# cloudfactory-sftp"' "$HERE/../agent/internal/actions/sftp.go"; then PASS=$((PASS + 1)); else FAIL=$((FAIL + 1)); echo 'FAIL: the SFTP firewall rule'; fi
# shellcheck disable=SC2016 # The pattern finds the text $SFTP_PORT in the script.
if grep -q -- '--sftp-port "\$SFTP_PORT"' "$HERE/install.sh"; then PASS=$((PASS + 1)); else FAIL=$((FAIL + 1)); echo 'FAIL: the agent does not get the SFTP port'; fi
# A firewall of the image (ufw or firewalld) would drop the connections that the Cloudfactory
# table accepts. The script turns it off before it loads the rules.
firewall_step=$(sed -n '/^step "Set the firewall"/,/^nft -f /p' "$HERE/install.sh")
if printf '%s' "$firewall_step" | grep -q 'ufw --force disable' && printf '%s' "$firewall_step" | grep -q 'systemctl disable --now --quiet firewalld'; then PASS=$((PASS + 1)); else FAIL=$((FAIL + 1)); echo 'FAIL: the script keeps ufw or firewalld on'; fi

# Audit finding S1: the firewall limits the connections that a website container opens. The
# tests read the rules that the script prints, with fake user IDs.
firewall() {
	root=$(fake debian 13)
	# shellcheck disable=SC2016 # $* expands in the fake command.
	printf '#!/bin/sh\ncase "$*" in *cf-edge*) echo 991 ;; *cf-panel*) echo 992 ;; *) echo 0 ;; esac\n' >"$root/bin/id"
	CF_TEST_ROOT="$root" CF_TEST_PRINT=firewall PATH="$root/bin:$PATH" sh "$WORK/install.sh" --check $panel "$@" 2>&1 | sed '1,/^All checks passed\.$/d'
}
# rule checks that a file of rules has, or does not have, a line.
rule() {
	name=$1 want=$2 text=$3 file=$4
	if grep -qxF -- "    $text" "$file"; then got=yes; else got=no; fi
	if [ "$got" = "$want" ]; then PASS=$((PASS + 1)); else FAIL=$((FAIL + 1)); printf 'FAIL: %s\n' "$name"; fi
}
# line gives the line number of a rule, or 0.
line() { grep -nxF -- "    $1" "$2" | head -n 1 | cut -d: -f1 | grep . || echo 0; }

firewall >"$WORK/default.nft"
# DNS hosting: the agent adds the rules of the DNS server to the firewall file, after the rule
# of port 22 and after the redirect of port 80. The script keeps them when it runs again.
rule "a server with no DNS zones has port 53 closed" no 'meta l4proto { tcp, udp } th dport { 53, 8053 } accept # cloudfactory-dns' "$WORK/default.nft"
rule "the agent finds the rule of port 22" yes 'tcp dport 22 accept' "$WORK/default.nft"
rule "the agent finds the redirect of port 80" yes 'tcp dport 80 redirect to :8080' "$WORK/default.nft"
firewall_dns() {
	root=$(fake debian 13)
	# shellcheck disable=SC2016 # $* expands in the fake command.
	printf '#!/bin/sh\ncase "$*" in *cf-edge*) echo 991 ;; *cf-panel*) echo 992 ;; *) echo 0 ;; esac\n' >"$root/bin/id"
	mkdir -p "$root/etc"
	printf '    meta l4proto { tcp, udp } th dport { 53, 8053 } accept # cloudfactory-dns\n' >"$root/etc/nftables.d-cloudfactory.nft"
	CF_TEST_ROOT="$root" CF_TEST_PRINT=firewall PATH="$root/bin:$PATH" sh "$WORK/install.sh" --check $panel 2>&1 | sed '1,/^All checks passed\.$/d'
}
firewall_dns >"$WORK/dns.nft"
rule "the script keeps the open DNS port" yes 'meta l4proto { tcp, udp } th dport { 53, 8053 } accept # cloudfactory-dns' "$WORK/dns.nft"
rule "the script keeps the redirect of the DNS port" yes 'meta l4proto { tcp, udp } th dport 53 redirect to :8053 # cloudfactory-dns' "$WORK/dns.nft"
firewall_sftp() {
	root=$(fake debian 13)
	# shellcheck disable=SC2016 # $* expands in the fake command.
	printf '#!/bin/sh\ncase "$*" in *cf-edge*) echo 991 ;; *cf-panel*) echo 992 ;; *) echo 0 ;; esac\n' >"$root/bin/id"
	mkdir -p "$root/etc"
	printf '    tcp dport 2222 accept # cloudfactory-sftp\n' >"$root/etc/nftables.d-cloudfactory.nft"
	CF_TEST_ROOT="$root" CF_TEST_PRINT=firewall PATH="$root/bin:$PATH" sh "$WORK/install.sh" --check $panel 2>&1 | sed '1,/^All checks passed\.$/d'
}
firewall_sftp >"$WORK/sftp.nft"
rule "the script keeps a custom SFTP port on re-run" yes 'tcp dport 2222 accept # cloudfactory-sftp' "$WORK/sftp.nft"
if grep -q 'dnsRuleMarker = "# cloudfactory-dns"' "$HERE/../agent/internal/actions/dns.go"; then PASS=$((PASS + 1)); else FAIL=$((FAIL + 1)); echo 'FAIL: the marker of the DNS firewall rules'; fi
rule "the website users go to the website chain" yes 'ct state new meta skuid 20000-59999 jump websites' "$WORK/default.nft"
rule "a website reaches the database servers of its customer" yes 'meta skuid . ip daddr . tcp dport @database_access accept' "$WORK/default.nft"
rule "the rule of the database servers has no list of ports" no 'meta skuid . ip daddr @database_access tcp dport { 3306, 5432, 6379 } accept' "$WORK/default.nft"
# No website connects to a database on the service address: each database is in a database
# server of its customer, on the database network.
rule "the service address has no database ports for the websites" no 'ip daddr 169.254.77.1 tcp dport { 3306, 5432 } accept' "$WORK/default.nft"
rule "the rule for the edge proxy has no database ports" no 'ct state new ip daddr 169.254.77.1 tcp dport != { 3306, 5432, 19432 } meta skuid != { 0, 991 } reject with tcp reset' "$WORK/default.nft"
rule "only root and the websites reach the database network" yes 'ct state new ip daddr 169.254.80.0/20 meta skuid != 0 meta skuid != 20000-59999 jump refuse' "$WORK/default.nft"
rule "the set of the database access has the UID, the address and the port" yes 'typeof meta skuid . ip daddr . tcp dport' "$WORK/default.nft"
# Each database server has its own Unix user. A database server opens no connection.
rule "the users of the database servers open no connection" yes 'ct state new meta skuid 10000-19999 jump refuse' "$WORK/default.nft"
rule "the rule of the database users is only for new connections" no 'meta skuid 10000-19999 jump refuse' "$WORK/default.nft"
rule "a website reaches the DNS resolver" yes 'meta l4proto { tcp, udp } th dport 53 accept' "$WORK/default.nft"
rule "a website does not reach the services of the server" yes 'fib daddr type { local, broadcast, multicast } jump refuse' "$WORK/default.nft"
rule "a website does not reach link-local and private networks" yes 'ip daddr { 0.0.0.0/8, 10.0.0.0/8, 100.64.0.0/10, 127.0.0.0/8, 168.63.129.16, 169.254.0.0/16, 172.16.0.0/12, 192.168.0.0/16, 224.0.0.0/3 } jump refuse' "$WORK/default.nft"
rule "a website does not reach private IPv6 networks" yes 'ip6 daddr { ::1, fc00::/7, fe80::/10, ff00::/8 } jump refuse' "$WORK/default.nft"
rule "a website does not send email directly" yes 'tcp dport 25 jump refuse' "$WORK/default.nft"
# A browser on this server opens https://panel.localhost on port 443. The connection does not
# go through the prerouting chain, so the output chain of the NAT table redirects it.
rule "local connections to port 80 go to the edge proxy" yes 'fib daddr type local tcp dport 80 redirect to :8080' "$WORK/default.nft"
rule "local connections to port 443 go to the edge proxy" yes 'fib daddr type local tcp dport 443 redirect to :8443' "$WORK/default.nft"
rule "local HTTP/3 connections go to the edge proxy" yes 'fib daddr type local udp dport 443 redirect to :8443' "$WORK/default.nft"
rule "the redirects of local connections are in the NAT table" yes 'type nat hook output priority -100;' "$WORK/default.nft"
# pasta closes a connection from a loopback address, because gVisor does not listen on the
# loopback interface of the container. The redirected connections from 127.0.0.0/8 get the
# service address as their source. A connection from ::1 is not redirected, so it is refused.
rule "local connections from a loopback address get the service address" yes 'ip saddr 127.0.0.0/8 ct status dnat meta l4proto { tcp, udp } th dport { 8080, 8443 } snat ip to 169.254.77.1' "$WORK/default.nft"
rule "the source address changes in the NAT table" yes 'type nat hook postrouting priority 100;' "$WORK/default.nft"
rule "local connections from ::1 are not redirected" yes 'ip6 saddr ::1 return' "$WORK/default.nft"
if [ "$(line 'ip6 saddr ::1 return' "$WORK/default.nft")" -lt "$(line 'fib daddr type local tcp dport 80 redirect to :8080' "$WORK/default.nft")" ]; then PASS=$((PASS + 1)); else FAIL=$((FAIL + 1)); echo 'FAIL: the rule for ::1 comes after the redirects'; fi
rule "the panel database rule has the user of the panel" yes 'ct state new ip daddr 169.254.77.1 tcp dport 19432 meta skuid != { 0, 992 } reject with tcp reset' "$WORK/default.nft"
# A Unix user can connect to its ports on the service address, for example the mail server to
# its virus scanner. The agent adds the elements of the set in its files. The rule comes before
# the rules that close the service address, and the set comes before the chains.
rule "the set of the service access has the UID and the port" yes 'typeof meta skuid . tcp dport' "$WORK/default.nft"
rule "a service user reaches its ports on the service address" yes 'ct state new ip daddr 169.254.77.1 meta skuid . tcp dport @service_access accept' "$WORK/default.nft"
service=$(line 'ct state new ip daddr 169.254.77.1 meta skuid . tcp dport @service_access accept' "$WORK/default.nft")
service_set=$(grep -nxF '  set service_access {' "$WORK/default.nft" | head -n 1 | cut -d: -f1 | grep . || echo 0)
if [ "$service" -gt 0 ] && [ "$service" -lt "$(line 'ct state new ip daddr 169.254.77.1 tcp dport 19432 meta skuid != { 0, 992 } reject with tcp reset' "$WORK/default.nft")" ] &&
	[ "$service_set" -gt 0 ] && [ "$service_set" -lt "$(grep -n '^  chain ' "$WORK/default.nft" | head -n 1 | cut -d: -f1)" ] &&
	grep -rq --include='*.go' --exclude='*_test.go' 'add element inet cloudfactory service_access ' "$HERE/../agent/internal/actions"; then
	PASS=$((PASS + 1))
else
	FAIL=$((FAIL + 1))
	echo 'FAIL: the rule of the service access'
fi
# The rule for the ports of the other websites comes before the website chain.
other=$(line 'ct state new ip daddr 169.254.77.1 tcp dport != 19432 meta skuid != { 0, 991 } reject with tcp reset' "$WORK/default.nft")
jump=$(line 'ct state new meta skuid 20000-59999 jump websites' "$WORK/default.nft")
local_rule=$(line 'fib daddr type { local, broadcast, multicast } jump refuse' "$WORK/default.nft")
if [ "$other" -gt 0 ] && [ "$other" -lt "$jump" ]; then PASS=$((PASS + 1)); else FAIL=$((FAIL + 1)); echo 'FAIL: the order of the website firewall rules'; fi
# Each customer has its own database servers. The rule that closes the database network for
# the other users comes before the website chain. The rule for the database servers of the
# customer of a website is the first rule of the website chain: it comes before the rule that
# closes the addresses of the server. The set that it uses comes before the chains.
network=$(line 'ct state new ip daddr 169.254.80.0/20 meta skuid != 0 meta skuid != 20000-59999 jump refuse' "$WORK/default.nft")
access=$(line 'meta skuid . ip daddr . tcp dport @database_access accept' "$WORK/default.nft")
chain=$(grep -nxF '  chain websites {' "$WORK/default.nft" | head -n 1 | cut -d: -f1 | grep . || echo 0)
access_set=$(grep -nxF '  set database_access {' "$WORK/default.nft" | head -n 1 | cut -d: -f1 | grep . || echo 0)
first_chain=$(grep -n '^  chain ' "$WORK/default.nft" | head -n 1 | cut -d: -f1 | grep . || echo 0)
if [ "$network" -gt 0 ] && [ "$network" -lt "$jump" ] && [ "$chain" -gt 0 ] && [ "$access" -lt "$local_rule" ] && [ "$access_set" -gt 0 ] && [ "$access_set" -lt "$first_chain" ] &&
	[ "$(sed -n "$((chain + 1)),${access}p" "$WORK/default.nft" | grep -cv '^ *#')" -eq 1 ]; then
	PASS=$((PASS + 1))
else
	FAIL=$((FAIL + 1))
	echo 'FAIL: the order of the firewall rules of the database servers'
fi
# The last line includes the files of the agent, after the table. The agent writes the
# database access of the websites there.
if [ "$(grep -v -e '^$' -e '^#' "$WORK/default.nft" | tail -n 2 | tr '\n' ' ')" = '} include "/etc/cloudfactory/firewall/*.nft" ' ]; then PASS=$((PASS + 1)); else FAIL=$((FAIL + 1)); echo 'FAIL: the firewall rules do not include the files of the agent'; fi
# The installer and the agent use the same database network, the same address of the host in
# it, the same set and the same file of elements.
# shellcheck disable=SC2016 # The patterns are text of the script, not variables of this test.
if grep -qx 'DATABASE_NETWORK=169.254.80.0/20' "$HERE/install.sh" && grep -qx 'DATABASE_CLIENT_ADDRESS=169.254.80.1' "$HERE/install.sh" &&
	grep -q 'DatabaseNetwork = "169.254.80.0/20"' "$HERE/../agent/internal/quadlet/quadlet.go" &&
	grep -q 'DatabaseClientAddress = "169.254.80.1"' "$HERE/../agent/internal/quadlet/quadlet.go" &&
	grep -q 'databaseAccessSet  = "database_access"' "$HERE/../agent/internal/actions/instances.go" &&
	grep -q 'databaseAccessFile = "database-access.nft"' "$HERE/../agent/internal/actions/instances.go" &&
	grep -q '$CF_ETC/firewall/database-access.nft' "$HERE/install.sh" &&
	grep -q 'install -d -m 0755 "$CF_ETC/firewall"' "$HERE/install.sh"; then
	PASS=$((PASS + 1))
else
	FAIL=$((FAIL + 1))
	echo 'FAIL: the installer and the agent do not agree about the database network'
fi
# The address unit adds the database network to "lo" at each start of the server, and a second
# run of the installer starts the unit again.
# shellcheck disable=SC2016 # The patterns are text of the script, not variables of this test.
if grep -qxF 'ExecStart=/usr/sbin/ip address replace $DATABASE_CLIENT_ADDRESS/${DATABASE_NETWORK#*/} dev lo' "$HERE/install.sh" &&
	grep -q '^systemctl restart cloudfactory-address.service$' "$HERE/install.sh"; then
	PASS=$((PASS + 1))
else
	FAIL=$((FAIL + 1))
	echo 'FAIL: the address unit does not add the database network'
fi
# The user services get the time to stop their containers. The file comes after "timeout.conf"
# of Ubuntu (5 seconds). The time is longer than the time that Podman gives a database server.
stop_file=$(sed -n 's#^cat >/etc/systemd/system/user@\.service\.d/\(.*\) <<.UNIT.$#\1#p' "$HERE/install.sh" | grep -v '^cloudfactory-delegate\.conf$')
stop_time=$(sed -n "/^cat >.*user@\\.service\\.d\\/$stop_file /,/^UNIT\$/s/^TimeoutStopSec=//p" "$HERE/install.sh")
if [ "$stop_file" = zz-cloudfactory-stop.conf ] && [ "$(printf '%s\n' timeout.conf "$stop_file" | LC_ALL=C sort | tail -n 1)" = "$stop_file" ] &&
	[ "$stop_time" = 120 ] &&
	grep -q '^const DatabaseStopSeconds = 60$' "$HERE/../agent/internal/quadlet/quadlet.go"; then
	PASS=$((PASS + 1))
else
	FAIL=$((FAIL + 1))
	echo "FAIL: the stop time of the user services is not correct (file '$stop_file', time '$stop_time')"
fi

firewall --allow-website-smtp --allow-website-network 10.0.5.0/24 --allow-website-network fd00:1::/64 --allow-website-network 192.168.7.9 >"$WORK/allowed.nft"
rule "--allow-website-smtp opens port 25" no 'tcp dport 25 jump refuse' "$WORK/allowed.nft"
rule "--allow-website-network opens an IPv4 network" yes 'ip daddr 10.0.5.0/24 accept' "$WORK/allowed.nft"
rule "--allow-website-network opens an IPv6 network" yes 'ip6 daddr fd00:1::/64 accept' "$WORK/allowed.nft"
rule "--allow-website-network opens one address" yes 'ip daddr 192.168.7.9 accept' "$WORK/allowed.nft"
rule "the other private networks stay closed" yes 'fib daddr type { local, broadcast, multicast } jump refuse' "$WORK/allowed.nft"
if [ "$(line 'ip daddr 10.0.5.0/24 accept' "$WORK/allowed.nft")" -lt "$(line 'fib daddr type { local, broadcast, multicast } jump refuse' "$WORK/allowed.nft")" ]; then PASS=$((PASS + 1)); else FAIL=$((FAIL + 1)); echo 'FAIL: a permitted network comes after the rule that closes it'; fi
for bad in example.com 10.0.0.0/8/1 0.0.0.0/0 '10.0.0.1;drop' 10.0.0.1/ fd00::1.2 1234; do
	expect "website network $bad stops" 1 "--allow-website-network $bad is not an IP address or a network." "$(fake debian 13)" $panel --allow-website-network "$bad"
done
# nftables checks the syntax of the rules, when the test runs as root on a system with nft.
if command -v nft >/dev/null 2>&1 && printf 'table inet cloudfactory_test\n' | nft -c -f - 2>/dev/null; then
	for file in default allowed dns; do
		if nft -c -f "$WORK/$file.nft"; then PASS=$((PASS + 1)); else FAIL=$((FAIL + 1)); printf 'FAIL: nft refuses the %s firewall rules\n' "$file"; fi
	done
else
	echo 'Note: nft cannot run here, so nftables did not check the syntax of the firewall rules.'
fi
# The agent makes the website users in the UID range of the firewall, and it does not start a
# website as a user that is not in the range.
if grep -q '^WEBSITE_UID_MIN=20000$' "$HERE/install.sh" && grep -q '^WEBSITE_UID_MAX=59999$' "$HERE/install.sh" &&
	grep -q 'WebsiteIDMin = 20000$' "$HERE/../agent/internal/host/host.go" && grep -q 'WebsiteIDMax = 59999$' "$HERE/../agent/internal/host/host.go" &&
	grep -q 'addUser(ctx, unixUser, h.Home(unixUser), WebsiteIDMin, WebsiteIDMax, ' "$HERE/../agent/internal/host/host.go" &&
	grep -q '"UID_MIN="+lo, "-K", "UID_MAX="+hi' "$HERE/../agent/internal/host/host.go"; then
	PASS=$((PASS + 1))
else
	FAIL=$((FAIL + 1))
	echo 'FAIL: the agent and the firewall use different UID ranges for the website users'
fi
# The agent makes the user of each database server in the UID range of the firewall. The
# range is below the range of the website users, and above the IDs of the users that the
# operating system and an administrator make.
if grep -q '^DATABASE_UID_MIN=10000$' "$HERE/install.sh" && grep -q '^DATABASE_UID_MAX=19999$' "$HERE/install.sh" &&
	grep -q 'DatabaseIDMin = 10000$' "$HERE/../agent/internal/host/host.go" && grep -q 'DatabaseIDMax = 19999$' "$HERE/../agent/internal/host/host.go" &&
	grep -q 'addUser(ctx, unixUser, home, DatabaseIDMin, DatabaseIDMax, ' "$HERE/../agent/internal/host/host.go"; then
	PASS=$((PASS + 1))
else
	FAIL=$((FAIL + 1))
	echo 'FAIL: the agent and the firewall use different UID ranges for the users of the database servers'
fi
# The rule of the database users comes before the website chain, and after the rule that
# closes the database network.
users_rule=$(line 'ct state new meta skuid 10000-19999 jump refuse' "$WORK/default.nft")
if [ "$users_rule" -gt "$network" ] && [ "$users_rule" -lt "$jump" ]; then PASS=$((PASS + 1)); else FAIL=$((FAIL + 1)); echo 'FAIL: the order of the rule of the database users'; fi
# Audit finding R9: needrestart restarts the services after an update, but not the agent.
# shellcheck disable=SC2016 # The pattern is text of the script, not a variable of this test.
if grep -q '^cat >/etc/needrestart/conf.d/50-cloudfactory.conf' "$HERE/install.sh" && grep -qF '$nrconf{override_rc}{qr(^cf-agent\.service$)} = 0;' "$HERE/install.sh" &&
	! grep -q '"needrestart", "-r", "a", "-b"' "$HERE/../agent/internal/hostupdate/hostupdate.go"; then
	PASS=$((PASS + 1))
else
	FAIL=$((FAIL + 1))
	echo 'FAIL: the needrestart settings'
fi

# The step counter agrees with the steps: all steps for --join, and two more for a new panel.
# The panel steps are in an "if" block, so they have a tab before "step".
common=$(grep -c '^step "' "$HERE/install.sh")
panel_only=$(grep -c "^	step \"" "$HERE/install.sh")
if grep -qx "STEPS=$common" "$HERE/install.sh" && grep -qxF "[ \"\$MODE\" = panel ] && STEPS=$((common + panel_only))" "$HERE/install.sh"; then
	PASS=$((PASS + 1))
else
	FAIL=$((FAIL + 1))
	printf 'FAIL: STEPS does not agree with the %d steps and the %d panel steps\n' "$common" "$panel_only"
fi

# The disk quotas. The script turns on user quotas on the file system of the websites and of
# the database servers. The tests run the step with fake commands, which write their arguments
# to the file "calls". The fake file systems have the type in "fstype". The quotas of the root
# file system are on when the file "on_" is there, and "on_var_lib_cf-db" is for a file system
# at /var/lib/cf-db. "quotaon" turns them on only after a remount with the quota options
# ("remounted_"), or on a file system that always counts ("feature"). As the real command, it
# has the exit status 0 also when it turns on nothing.
quota_root() {
	root="$WORK/quota-$1"
	cp -R "$(fake debian 13)" "$root"
	printf '%s\n' "${2:-ext4}" >"$root/fstype"
	# shellcheck disable=SC2016 # The variables expand in the fake commands.
	{
		printf '#!/bin/sh\necho "findmnt $*" >>"%s/calls"\n' "$root"
		printf 'case "$*" in *TARGET*) case "$*" in *cf-db) cat "%s/db-target" 2>/dev/null || echo / ;; *) echo / ;; esac ;; *FSTYPE*) cat "%s/fstype" ;; esac\n' "$root" "$root"
	} >"$root/bin/findmnt"
	# shellcheck disable=SC2016
	{
		printf '#!/bin/sh\nR=%s\n' "$root"
		printf 'slug=$(printf "%%s" "$3$2" | sed "s/^--user//; s/--user$//" | tr / _)\n'
		printf 'case "$1" in --print-state) if [ -e "$R/on$slug" ]; then echo "user quota on $3 (/dev/vda1) is on"; else echo "user quota on $3 (/dev/vda1) is off"; fi; exit 0 ;; esac\n'
		printf 'echo "quotaon $*" >>"$R/calls"\n'
		printf 'if [ -e "$R/remounted$slug" ] || [ -e "$R/feature" ]; then : >"$R/on$slug"; exit 0; fi\n'
		printf 'echo "quotaon: Mountpoint (or device) $2 not found or has no quota enabled." >&2\nexit 0\n'
	} >"$root/bin/quotaon"
	# shellcheck disable=SC2016
	printf '#!/bin/sh\necho "mount $*" >>"%s/calls"\n[ -e "%s/no-remount" ] && exit 32\n: >"%s/remounted$(printf "%%s" "$3" | tr / _)"\n' "$root" "$root" "$root" >"$root/bin/mount"
	for command in quotacheck systemctl; do
		# shellcheck disable=SC2016
		printf '#!/bin/sh\necho "%s $*" >>"%s/calls"\n' "$command" "$root" >"$root/bin/$command"
	done
	chmod +x "$root/bin/findmnt" "$root/bin/quotaon" "$root/bin/mount" "$root/bin/quotacheck" "$root/bin/systemctl"
	: >"$root/calls"
	printf '%s' "$root"
}
quotas() {
	CF_TEST_ROOT="$1" CF_TEST_PRINT=quotas PATH="$1/bin:$PATH" sh "$WORK/install.sh" --check $panel 2>&1 | sed '1,/^All checks passed\.$/d'
}
# said checks the text that the quota step printed. called checks a command of the step.
said() {
	if printf '%s' "$3" | grep -qF -- "$2"; then PASS=$((PASS + 1)); else FAIL=$((FAIL + 1)); printf 'FAIL: %s\n%s\n\n' "$1" "$3"; fi
}
called() {
	name=$1 want=$2 text=$3 root=$4
	if grep -qxF -- "$text" "$root/calls"; then got=yes; else got=no; fi
	if [ "$got" = "$want" ]; then PASS=$((PASS + 1)); else FAIL=$((FAIL + 1)); printf 'FAIL: %s\n' "$name"; cat "$root/calls"; fi
}

root=$(quota_root ext4)
out=$(quotas "$root")
said "the script turns on the quotas of an ext4 file system" "/ (ext4): the script turned on the user quotas." "$out"
case "$out" in *"get their disk limits now"*) FAIL=$((FAIL + 1)); echo 'FAIL: a server with no websites gets no message about the limits of websites' ;; *) PASS=$((PASS + 1)) ;; esac
called "the file system gets the journaled quota options" yes "mount -o remount,usrjquota=aquota.user,jqfmt=vfsv1 /" "$root"
called "the script makes the quota file" yes "quotacheck -cum /" "$root"
called "the unit turns on the quotas at each start" yes "systemctl enable cloudfactory-quota.service" "$root"
if [ "$(grep -c '^mount ' "$root/calls")" -eq 1 ] && [ "$(cat "$root/etc/cloudfactory/quota-mounts")" = "/" ]; then
	PASS=$((PASS + 1))
else
	FAIL=$((FAIL + 1))
	echo 'FAIL: one file system with the two directories gets the quotas one time'
fi
# shellcheck disable=SC2016 # The pattern is text of the program, not a variable of this test.
if sh -n "$root/usr/local/lib/cloudfactory/quota-on" && grep -qF 'mount -o "remount,usrjquota=aquota.user,jqfmt=vfsv1" "$mount"' "$root/usr/local/lib/cloudfactory/quota-on" &&
	grep -qxF 'done </etc/cloudfactory/quota-mounts' "$root/usr/local/lib/cloudfactory/quota-on" &&
	grep -qxF 'Before=systemd-logind.service systemd-user-sessions.service cf-agent.service cf-sftp.service' "$root/etc/systemd/system/cloudfactory-quota.service"; then
	PASS=$((PASS + 1))
else
	FAIL=$((FAIL + 1))
	echo 'FAIL: the program and the unit that turn on the quotas at each start'
fi
# The program of the unit, with the fake commands: the quotas are off after a restart.
rm "$root/on_" "$root/remounted_"
: >"$root/calls"
sed "s#/etc/cloudfactory/quota-mounts#$root/etc/cloudfactory/quota-mounts#" "$root/usr/local/lib/cloudfactory/quota-on" >"$root/quota-on.sh"
if PATH="$root/bin:$PATH" sh "$root/quota-on.sh" && [ -e "$root/on_" ]; then PASS=$((PASS + 1)); else FAIL=$((FAIL + 1)); echo 'FAIL: the unit turns on the quotas after a restart'; fi
called "the unit gives the file system the quota options" yes "mount -o remount,usrjquota=aquota.user,jqfmt=vfsv1 /" "$root"
called "the unit does not make a new quota file" no "quotacheck -cum /" "$root"
# A second run of the script: the quotas are on, and the file system stays in the list.
: >"$root/calls"
out=$(quotas "$root")
said "a second run finds the quotas" "/ (ext4): the user quotas are on." "$out"
called "a second run does not mount the file system again" no "mount -o remount,usrjquota=aquota.user,jqfmt=vfsv1 /" "$root"
if [ "$(cat "$root/etc/cloudfactory/quota-mounts")" = "/" ]; then PASS=$((PASS + 1)); else FAIL=$((FAIL + 1)); echo 'FAIL: a second run keeps the list of the unit'; fi
# The program of the unit on a file system that refuses the options after a restart: the
# program tells the cause and has a failure status, so that systemd shows the unit as failed.
rm "$root/on_" "$root/remounted_"
: >"$root/no-remount"
if PATH="$root/bin:$PATH" sh "$root/quota-on.sh" 2>"$root/quota-on.err"; then got=0; else got=$?; fi
if [ "$got" -eq 1 ] && [ ! -e "$root/on_" ] && grep -qF 'cannot turn on the user quotas on /.' "$root/quota-on.err"; then
	PASS=$((PASS + 1))
else
	FAIL=$((FAIL + 1))
	echo 'FAIL: the unit reports a file system that refuses the quota options'
	cat "$root/quota-on.err"
fi

# A server that has websites: the script tells the operator that the websites get their limits.
root=$(quota_root websites)
mkdir -p "$root/srv/cloudfactory/sites/acme_yz3g"
out=$(quotas "$root")
said "a server with websites gets a message about the new limits" "The websites of this server get their disk limits now." "$out"

# Quotas that the operator turned on in /etc/fstab: the script changes nothing and makes no unit.
root=$(quota_root operator)
: >"$root/on_"
out=$(quotas "$root")
said "quotas of the operator stay" "/ (ext4): the user quotas are on." "$out"
if [ ! -e "$root/etc/cloudfactory/quota-mounts" ] && [ ! -e "$root/etc/systemd/system/cloudfactory-quota.service" ] && ! grep -q '^mount \|^quotacheck ' "$root/calls"; then
	PASS=$((PASS + 1))
else
	FAIL=$((FAIL + 1))
	echo 'FAIL: the script makes no unit for the quotas of the operator'
fi

# An ext4 file system with the feature "quota" needs no mount options and no quota file.
root=$(quota_root feature)
: >"$root/feature"
out=$(quotas "$root")
said "an ext4 file system that always counts" "/ (ext4): the script turned on the user quotas." "$out"
called "the feature needs no mount options" no "mount -o remount,usrjquota=aquota.user,jqfmt=vfsv1 /" "$root"

# A file system that refuses the options, for example in a container: the installation continues.
root=$(quota_root container)
: >"$root/no-remount"
out=$(quotas "$root")
said "a file system that refuses the quota options" "/ (ext4): the file system does not accept the quota options" "$out"
called "no quota file after a refused remount" no "quotacheck -cum /" "$root"
if [ ! -e "$root/etc/systemd/system/cloudfactory-quota.service" ]; then PASS=$((PASS + 1)); else FAIL=$((FAIL + 1)); echo 'FAIL: no unit when the quotas are off'; fi

root=$(quota_root xfs xfs)
out=$(quotas "$root")
said "XFS needs the option at mount time" "/ (xfs): XFS accepts the quota option only when it mounts the file system." "$out"
called "the script does not mount XFS again" no "mount -o remount,usrjquota=aquota.user,jqfmt=vfsv1 /" "$root"
root=$(quota_root btrfs btrfs)
out=$(quotas "$root")
said "a file system type with no user quotas" "/ (btrfs): the script cannot turn on user quotas on this type of file system." "$out"
# Without user quotas, the agent applies a disk limit with a disk image, which needs loop
# devices. The script tells the operator the result for this server.
said "no user quotas and no loop devices" "The server has no loop devices (/dev/loop-control), so it does not apply the disk limits." "$out"
mkdir -p "$root/dev"
: >"$root/dev/loop-control"
out=$(quotas "$root")
said "no user quotas, with loop devices" "/ (btrfs): the script cannot turn on user quotas on this type of file system. Each new website and each new database server with a disk limit gets a disk image." "$out"

# The database servers on their own file system: the two file systems get the quotas.
root=$(quota_root two)
echo /var/lib/cf-db >"$root/db-target"
out=$(quotas "$root")
said "the file system of the database servers" "/var/lib/cf-db (ext4): the script turned on the user quotas." "$out"
if [ "$(tr '\n' ' ' <"$root/etc/cloudfactory/quota-mounts")" = "/ /var/lib/cf-db " ]; then PASS=$((PASS + 1)); else FAIL=$((FAIL + 1)); echo 'FAIL: the list has the two file systems'; cat "$root/etc/cloudfactory/quota-mounts"; fi

# The agent finds the quotas at its start, so the script starts it again after new quotas.
# shellcheck disable=SC2016 # The pattern is text of the script, not a variable of this test.
if grep -qxF 'if { [ "$AGENT_CHANGED" -eq 1 ] || [ "$QUOTAS_CHANGED" -eq 1 ]; } && systemctl is-active --quiet cf-agent.service; then' "$HERE/install.sh" &&
	[ "$(grep -c '^	QUOTAS_CHANGED=1$' "$HERE/install.sh")" -eq 1 ]; then
	PASS=$((PASS + 1))
else
	FAIL=$((FAIL + 1))
	echo 'FAIL: the agent starts again after new quotas'
fi

# The operator can refuse the quotas, and the step is before the first website.
expect "--no-disk-quotas is an option" 0 "All checks passed." "$(fake debian 13)" $panel --no-disk-quotas
# shellcheck disable=SC2016 # The pattern is text of the script, not a variable of this test.
if grep -qxF 'if [ "$DISK_QUOTAS" -eq 1 ]; then' "$HERE/install.sh" &&
	[ "$(grep -n '^step "Turn on the disk quotas"' "$HERE/install.sh" | cut -d: -f1)" -lt "$(grep -n '^step "Join the panel and start the agent"' "$HERE/install.sh" | cut -d: -f1)" ]; then
	PASS=$((PASS + 1))
else
	FAIL=$((FAIL + 1))
	echo 'FAIL: the quota step and its option'
fi

root=$(fake debian 13)
rm "$root/sys/fs/cgroup/cgroup.controllers"
expect "cgroup v2 is necessary" 1 "cgroup v2 is not mounted" "$root" $panel

root=$(fake debian 13)
printf 'MemTotal:        900000 kB\n' >"$root/proc/meminfo"
expect "memory is checked" 1 "Cloudfactory needs" "$root" $panel

# The unchanged script (with no release values) must stop.
out=$(CF_TEST_ROOT="$(fake debian 13)" PATH="$WORK/root-debian-13/bin:$PATH" sh "$HERE/install.sh" --check $panel 2>&1)
if printf '%s' "$out" | grep -qF "this script has no release version"; then PASS=$((PASS + 1)); else FAIL=$((FAIL + 1)); printf 'FAIL: unreleased script\n%s\n' "$out"; fi

printf '%d passed, %d failed\n' "$PASS" "$FAIL"
[ "$FAIL" -eq 0 ]
