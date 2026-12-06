#!/bin/sh
# Starts the virus scan of incoming mail (quadlet.MailScanUnit): clamd, and then clamav-milter,
# which connects the mail server to clamd. If one of them stops, or if clamd cannot scan, the
# script ends with an error, and systemd starts the container again. The settings are in
# /etc/clamav/clamd.conf and /etc/clamav/clamav-milter.conf.
set -eu
# clamd and clamav-milter write their log to the console. All of it goes to stderr.
exec 1>&2

clamd_pid=""
milter_pid=""
# stop_programs stops clamd and clamav-milter, and waits until they end.
stop_programs() {
	kill -TERM "$clamd_pid" 2>/dev/null || true
	if [ -n "$milter_pid" ]; then
		kill -TERM "$milter_pid" 2>/dev/null || true
	fi
	wait
}
# podman stops the container with SIGTERM.
trap 'trap - TERM INT; stop_programs; exit 143' TERM INT

# The check scan examines this small clean file. The script writes it before the first message
# arrives, while /tmp has space.
check_file=/tmp/cf-mail-scan-check.txt
printf 'Cloudfactory: a check of the virus scan of incoming mail.\n' >"$check_file"
# check_clamd scans the check file with clamd, and fails when clamd cannot scan. clamdscan
# passes the file descriptor of the file to clamd, as clamav-milter does with each message.
# Thus clamd does not copy the file, and the check does not fail when /tmp is full. During a
# reload of the signatures, the scans wait for the scans that run, then for 5 seconds at most
# (IdleTimeout in clamd.conf), then for the load. Thus the time limit is long.
check_clamd() {
	timeout 120 clamdscan --quiet --fdpass - <"$check_file"
}

clamd &
clamd_pid=$!
# clamd loads the signatures before it opens its socket. This takes about 10 seconds with the
# full signatures, and more on a slow server. clamav-milter starts when clamd answers, because
# until then it asks the senders of all messages to send them again later.
deadline=$(($(date +%s) + 300))
until clamdscan --ping 1 >/dev/null 2>&1; do
	if ! kill -0 "$clamd_pid" 2>/dev/null; then
		echo "cf-mail-scan: clamd stopped before it was ready." >&2
		exit 1
	fi
	if [ "$(date +%s)" -ge "$deadline" ]; then
		echo "cf-mail-scan: clamd was not ready after 300 seconds." >&2
		stop_programs
		exit 1
	fi
	sleep 1 &
	wait $! || true
done
clamav-milter &
milter_pid=$!
echo "cf-mail-scan: clamd is ready. clamav-milter started." >&2

# Each 60 seconds, the script does a check scan. clamd can stay alive and answer --ping, but
# fail all scans. For example, when a reload of the signatures fails, clamd has no signatures
# (ConcurrentDatabaseReload no in clamd.conf). Then clamav-milter asks the senders of all
# messages to send them again later. After 2 failed checks in a row, the script stops, and
# clamd loads all the signatures again when systemd starts the container again. The check
# runs in the background, so that the script can stop on SIGTERM while a check waits.
next_check=$(($(date +%s) + 60))
failed_checks=0
while kill -0 "$clamd_pid" 2>/dev/null && kill -0 "$milter_pid" 2>/dev/null; do
	if [ "$(date +%s)" -ge "$next_check" ]; then
		check_clamd &
		if wait $!; then
			failed_checks=0
		else
			failed_checks=$((failed_checks + 1))
			echo "cf-mail-scan: clamd did not scan the check file." >&2
		fi
		if [ "$failed_checks" -ge 2 ]; then
			echo "cf-mail-scan: clamd did not scan the check file 2 times in a row, possibly because a reload of the signatures failed. The scanner stops, and systemd starts it again." >&2
			stop_programs
			exit 1
		fi
		next_check=$(($(date +%s) + 60))
	fi
	sleep 2 &
	wait $! || true
done
if kill -0 "$clamd_pid" 2>/dev/null; then
	echo "cf-mail-scan: clamav-milter stopped." >&2
else
	echo "cf-mail-scan: clamd stopped." >&2
fi
stop_programs
exit 1
