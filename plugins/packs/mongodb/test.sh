#!/bin/sh
# The contract test of the example MongoDB pack (cf-database/1, docs/packs.md). It starts the
# image as the agent starts a database server, then runs each operation of /cf/manage and
# connects as a website user.
#
#   plugins/packs/mongodb/test.sh IMAGE
#
# CONTAINER selects the container program: docker (the default) or podman.
# SPDX-License-Identifier: AGPL-3.0-only
set -eu

image=${1:?give the image, for example cf-mongodb:test}
engine=${CONTAINER:-docker}
name=cf-mongodb-test-$$
net=$name-net
volume=$name-data
port=${PORT:-20000}
superuser=$(od -An -N24 -tx1 /dev/urandom | tr -d ' \n')
password=Website$(od -An -N12 -tx1 /dev/urandom | tr -d ' \n')
dump=$(mktemp)
rows=$(mktemp)
written=$(mktemp)

cleanup() {
	rm -f "$dump" "$rows" "$written"
	# -v: the base image has the volume /data/configdb too.
	"$engine" rm -f -v "$name" >/dev/null 2>&1 || true
	"$engine" volume rm -f "$volume" >/dev/null 2>&1 || true
	"$engine" network rm "$net" >/dev/null 2>&1 || true
}
trap cleanup EXIT

fail() {
	echo "FAIL: $*" >&2
	# The lines of cf-start and /cf/manage, and the warnings and errors of mongod.
	"$engine" logs "$name" 2>&1 | grep -Ev '^\{"t":.*"s":"(I|D[0-9])"' | tail -n 40 >&2 || true
	exit 1
}

# manage OPERATION [INPUT]: runs one operation, as the agent does.
manage() {
	input=${2:-}
	[ -n "$input" ] || input='{}'
	printf '%s\n' "$input" | "$engine" exec -i "$name" /cf/manage "$1"
}

# expect OPERATION INPUT ANSWER: the operation must give the answer.
expect() {
	got=$(manage "$1" "$2") || fail "$1 $2: exit status $?"
	[ "$got" = "$3" ] || fail "$1 $2: got $got, want $3"
}

# refuse OPERATION INPUT: the operation must fail.
refuse() {
	if manage "$1" "$2" >/dev/null 2>&1; then
		fail "$1 $2: no error"
	fi
}

# uri USER PASSWORD DATABASE [AUTHSOURCE]: the address that a website uses on the published
# port. A website user authenticates against the database with its own name.
uri() {
	printf 'mongodb://%s:%s@127.0.0.1:%s/%s?authSource=%s' "$1" "$2" "$port" "$3" "${4:-$1}"
}

# insert USER PASSWORD DATABASE DOCUMENT [AUTHSOURCE]: a website adds a document to the
# collection notes. The image has the database tools, so the test needs no other image.
insert() {
	printf '%s\n' "$4" | "$engine" run --rm -i --network host --entrypoint mongoimport "$image" \
		--quiet --uri="$(uri "$1" "$2" "$3" "${5:-}")" --collection=notes >/dev/null 2>&1
}

# notes USER PASSWORD DATABASE [AUTHSOURCE]: a website reads the collection notes. Each
# document is on one line.
notes() {
	"$engine" run --rm --network host --entrypoint mongoexport "$image" \
		--quiet --uri="$(uri "$1" "$2" "$3" "${4:-}")" --collection=notes --sort='{"_id":1}' 2>/dev/null
}

# remote_notes connects over an isolated container network so rootless Podman pasta does not
# rewrite the client source address to 127.0.0.1.
remote_notes() {
	"$engine" run --rm --network "$net" --entrypoint mongoexport "$image" \
		--quiet --uri="mongodb://$1:$2@$name:27017/$3?authSource=${4:-$1}" --collection=notes --sort='{"_id":1}' 2>/dev/null
}

# The settings of quadlet.DatabaseUnit: the user 999, a read-only root file system, no
# capabilities, a tmpfs on /tmp and the data directory of the pack. The agent sets the memory
# limit of the plan on the systemd service, outside the gVisor sandbox, so mongod sees the
# memory of the host. Thus the container has no memory limit either.
start() {
	"$engine" network create "$net" >/dev/null
	"$engine" run -d --name "$name" --network "$net" --user 999:999 --read-only --tmpfs /tmp --cap-drop=all --security-opt no-new-privileges \
		-v "$volume:/data/db" -p "127.0.0.1:$port:27017" -e "CF_SUPERUSER_PASSWORD=$superuser" "$image" >/dev/null
}

# cache MESSAGE: the different cache sizes in the log lines of mongod with the message.
cache() {
	"$engine" logs "$name" 2>&1 | grep -F "\"msg\":\"$1\"" | grep -o 'cache_size=[0-9]*[A-Z]*' | sort -u
}

wait_ready() {
	for _ in $(seq 1 90); do
		if [ "$(manage ready 2>/dev/null)" = '{"ready":true}' ]; then
			return 0
		fi
		sleep 2
	done
	fail "the server is not ready after 180 seconds"
}

start
# The first start makes the administrator on a server on 127.0.0.1:27018. Until the final
# server listens on port 27017, the answer is false.
wait_ready
echo "ok: ready"

# The caches have the sizes of mongod.conf, not sizes from the memory of the host. The
# smallest plan gives a database server 512 MB of memory.
[ "$(cache 'Opening WiredTiger')" = cache_size=256M ] || fail "the WiredTiger cache is not 256 MB: $(cache 'Opening WiredTiger')"
[ "$(cache 'Opening spill WiredTiger')" = cache_size=100M ] || fail "the spill WiredTiger cache is not 100 MB: $(cache 'Opening spill WiredTiger')"
echo "ok: cache sizes"

describe=$(manage describe) || fail "describe"
printf '%s\n' "$describe" | grep -q '"contract":"cf-database/1"' || fail "describe: $describe"
printf '%s\n' "$describe" | grep -q '"version":"[0-9]' || fail "describe: $describe"
echo "ok: describe $describe"

expect create-database '{"name":"shop_a1b2_app"}' '{}'
refuse create-database '{"name":"shop_a1b2_app"}'
expect create-database '{"name":"shop_a1b2_logs"}' '{}'
# A new database is empty, and the list of sizes has it.
manage sizes | grep -q '{"name":"shop_a1b2_logs","bytes":0}' || fail "sizes does not have the empty database"
echo "ok: create-database"

expect set-user "{\"user\":\"shop_a1b2_app\",\"password\":\"$password\",\"databases\":[{\"name\":\"shop_a1b2_app\",\"access\":\"readwrite\"}]}" '{}'
insert shop_a1b2_app "$password" shop_a1b2_app '{"_id":1,"body":"first"}' || fail "the website user cannot write"
[ "$(notes shop_a1b2_app "$password" shop_a1b2_app)" = '{"_id":1,"body":"first"}' ] || fail "the website user cannot read"
# The database of the user is its authentication database: the address needs no authSource.
[ "$("$engine" run --rm --network host --entrypoint mongoexport "$image" --quiet --collection=notes \
	--uri="mongodb://shop_a1b2_app:$password@127.0.0.1:$port/shop_a1b2_app" 2>/dev/null)" = '{"_id":1,"body":"first"}' ] ||
	fail "the website user cannot authenticate against its own database"
if notes shop_a1b2_app "$password" shop_a1b2_logs >/dev/null; then
	fail "the website user can read a database that it has no access to"
fi
if remote_notes root "$superuser" shop_a1b2_app admin >/dev/null; then
	fail "the administrator can connect on the published port"
fi
echo "ok: set-user readwrite"

# A new password replaces the password. The user has only SCRAM-SHA-256 credentials, as after
# createUser. Then the first password comes back.
password2=Website$(od -An -N12 -tx1 /dev/urandom | tr -d ' \n')
expect set-user "{\"user\":\"shop_a1b2_app\",\"password\":\"$password2\",\"databases\":[{\"name\":\"shop_a1b2_app\",\"access\":\"readwrite\"}]}" '{}'
if notes shop_a1b2_app "$password" shop_a1b2_app >/dev/null; then
	fail "the old password works after a password change"
fi
[ "$(notes shop_a1b2_app "$password2" shop_a1b2_app)" = '{"_id":1,"body":"first"}' ] || fail "the new password does not work"
# Only the administrator can read the users, on 127.0.0.1 in the container.
users=$("$engine" exec "$name" mongoexport --quiet --collection=system.users --query='{"_id":"shop_a1b2_app.shop_a1b2_app"}' \
	--uri="mongodb://root:$superuser@127.0.0.1:27017/admin?authSource=admin" 2>/dev/null) || fail "the administrator cannot read the users"
printf '%s\n' "$users" | grep -q '"SCRAM-SHA-256"' || fail "the user has no SCRAM-SHA-256 credentials: $users"
printf '%s\n' "$users" | grep -q '"SCRAM-SHA-1"' && fail "the user has SCRAM-SHA-1 credentials after a password change"
expect set-user "{\"user\":\"shop_a1b2_app\",\"password\":\"$password\",\"databases\":[{\"name\":\"shop_a1b2_app\",\"access\":\"readwrite\"}]}" '{}'
[ "$(notes shop_a1b2_app "$password" shop_a1b2_app | wc -l)" -eq 1 ] || fail "the first password does not come back"
echo "ok: set-user password"

# No password keeps the password. The list replaces the databases of the user.
expect set-user '{"user":"shop_a1b2_app","databases":[{"name":"shop_a1b2_app","access":"readonly"},{"name":"shop_a1b2_logs","access":"readwrite"}]}' '{}'
[ "$(notes shop_a1b2_app "$password" shop_a1b2_app | wc -l)" -eq 1 ] || fail "the read-only user cannot read"
if insert shop_a1b2_app "$password" shop_a1b2_app '{"_id":2,"body":"second"}'; then
	fail "the read-only user can write"
fi
insert shop_a1b2_app "$password" shop_a1b2_logs '{"_id":1,"body":"entry"}' || fail "the user cannot write to its second database"
refuse set-user '{"user":"shop_a1b2_new","databases":[]}'
# A second user with a different name reads the database of the first user.
expect set-user "{\"user\":\"shop_a1b2_ro\",\"password\":\"$password\",\"databases\":[{\"name\":\"shop_a1b2_app\",\"access\":\"readonly\"}]}" '{}'
[ "$(notes shop_a1b2_ro "$password" shop_a1b2_app | wc -l)" -eq 1 ] || fail "the second user cannot read"
echo "ok: set-user readonly"

sizes=$(manage sizes) || fail "sizes"
printf '%s\n' "$sizes" | grep -Eq '\{"name":"shop_a1b2_app","bytes":[1-9][0-9]*\}' || fail "sizes: $sizes"
printf '%s\n' "$sizes" | grep -Eq '\{"name":"shop_a1b2_logs","bytes":[1-9][0-9]*\}' || fail "sizes: $sizes"
printf '%s\n' "$sizes" | grep -Eq '"name":"(admin|config|local)"' && fail "sizes has a database of MongoDB: $sizes"
echo "ok: sizes $sizes"

# A collection with a dot in its name: the restore changes only the name of the database.
expect set-user "{\"user\":\"shop_a1b2_app\",\"databases\":[{\"name\":\"shop_a1b2_app\",\"access\":\"readwrite\"}]}" '{}'
printf '%s\n' '{"_id":1,"event":"login"}' | "$engine" run --rm -i --network host --entrypoint mongoimport "$image" \
	--quiet --uri="$(uri shop_a1b2_app "$password" shop_a1b2_app)" --collection=audit.log >/dev/null 2>&1 || fail "the website user cannot make a collection"
manage dump '{"name":"shop_a1b2_app"}' >"$dump" || fail "dump"
grep -aq 'shop_a1b2_app' "$dump" || fail "the dump has no database"
grep -aq 'audit.log' "$dump" || fail "the dump has no collection audit.log"
if grep -aq 'SCRAM-SHA-256' "$dump"; then
	fail "the dump has users"
fi
if gzip -t "$dump" 2>/dev/null; then
	fail "the dump is compressed"
fi
refuse dump '{"name":"shop_a1b2_none"}'
echo "ok: dump"

# A restore into a different database: a staging copy.
expect create-database '{"name":"shop_c3d4_app"}' '{}'
{ echo '{"name":"shop_c3d4_app"}'; cat "$dump"; } | "$engine" exec -i "$name" /cf/manage restore >/dev/null || fail "restore"
expect set-user "{\"user\":\"shop_c3d4_app\",\"password\":\"$password\",\"databases\":[{\"name\":\"shop_c3d4_app\",\"access\":\"readwrite\"}]}" '{}'
[ "$(notes shop_c3d4_app "$password" shop_c3d4_app)" = '{"_id":1,"body":"first"}' ] || fail "the copy has no data"
# An input that is not an archive does not change the database.
if printf '%s\n%s\n' '{"name":"shop_c3d4_app"}' 'not an archive' | "$engine" exec -i "$name" /cf/manage restore >/dev/null 2>&1; then
	fail "restore: no error for an input that is not an archive"
fi
[ "$(notes shop_c3d4_app "$password" shop_c3d4_app)" = '{"_id":1,"body":"first"}' ] || fail "an input that is not an archive changed the copy"
[ "$("$engine" run --rm --network host --entrypoint mongoexport "$image" --quiet --collection=audit.log \
	--uri="$(uri shop_c3d4_app "$password" shop_c3d4_app)" 2>/dev/null)" = '{"_id":1,"event":"login"}' ] || fail "the copy has no collection audit.log"
# A restore replaces the data, and the users keep their access.
insert shop_c3d4_app "$password" shop_c3d4_app '{"_id":3,"body":"third"}' || fail "the copy is not writable"
printf '%s\n' '{"_id":1}' | "$engine" run --rm -i --network host --entrypoint mongoimport "$image" \
	--quiet --uri="$(uri shop_c3d4_app "$password" shop_c3d4_app)" --collection=extra >/dev/null 2>&1 || fail "the copy is not writable"
{ echo '{"name":"shop_c3d4_app"}'; cat "$dump"; } | "$engine" exec -i "$name" /cf/manage restore >/dev/null || fail "restore"
[ "$(notes shop_c3d4_app "$password" shop_c3d4_app | wc -l)" -eq 1 ] || fail "the restore did not replace the data"
if "$engine" run --rm --network host --entrypoint mongoexport "$image" --quiet --collection=extra \
	--uri="$(uri shop_c3d4_app "$password" shop_c3d4_app)" 2>/dev/null | grep -q .; then
	fail "the restore kept a collection that is not in the dump"
fi
echo "ok: restore"

# one COLLECTION QUERY: a website reads one document of a collection of the copy.
one() {
	"$engine" run --rm --network host --entrypoint mongoexport "$image" --quiet --collection="$1" --query="$2" \
		--limit=1 --uri="$(uri shop_c3d4_app "$password" shop_c3d4_app)" 2>/dev/null
}

# A website writes during a restore, after the restore removed the database and before
# mongorestore loads a collection. mongorestore drops each collection before it loads it. Thus
# the collection gets only the data of the dump. The test stops the dump in the first of two
# large collections. Then the website writes a document of the dump to the second collection.
awk 'BEGIN { for (i = 0; i < 20000; i++) printf "{\"_id\":%d,\"body\":\"%0100d\"}\n", i, 0 }' >"$rows"
for collection in big_a big_b; do
	"$engine" run --rm -i --network host --entrypoint mongoimport "$image" --quiet --collection="$collection" \
		--uri="$(uri shop_c3d4_app "$password" shop_c3d4_app)" <"$rows" >/dev/null 2>&1 || fail "the website user cannot add documents"
done
manage dump '{"name":"shop_c3d4_app"}' >"$dump" || fail "dump"
# The last name in the archive is the end of the collection that mongorestore loads last.
second=$(grep -ao -e big_a -e big_b "$dump" | tail -n 1)
first=big_a
if [ "$second" = big_a ]; then
	first=big_b
fi
part=$(($(wc -c <"$dump") / 4))
{
	echo '{"name":"shop_c3d4_app"}'
	head -c "$part" "$dump"
	for _ in $(seq 1 30); do
		if [ -n "$(one "$first" '{}')" ] && [ -z "$(one "$second" '{}')" ]; then
			printf '%s\n' '{"_id":0,"body":"website"}' | "$engine" run --rm -i --network host --entrypoint mongoimport "$image" \
				--quiet --mode=upsert --collection="$second" --uri="$(uri shop_c3d4_app "$password" shop_c3d4_app)" >/dev/null 2>&1 &&
				echo written >"$written"
			break
		fi
		sleep 1
	done
	tail -c +"$((part + 1))" "$dump"
} | "$engine" exec -i "$name" /cf/manage restore >/dev/null || fail "a restore while a website writes"
[ -s "$written" ] || fail "the website did not write during the restore"
[ "$(one "$second" '{"_id":0}')" = "{\"_id\":0,\"body\":\"$(printf '%0100d' 0)\"}" ] ||
	fail "the restore kept a document that the website wrote during the restore: $(one "$second" '{"_id":0}')"
echo "ok: restore while a website writes"

# The access of the users goes with the database: a new database with the same name is empty
# for them. The user stays.
expect drop-database '{"name":"shop_c3d4_app"}' '{}'
expect create-database '{"name":"shop_c3d4_app"}' '{}'
if notes shop_c3d4_app "$password" shop_c3d4_app >/dev/null; then
	fail "the user has access to a new database with the name of a removed database"
fi
expect drop-database '{"name":"shop_c3d4_app"}' '{}'
expect drop-database '{"name":"shop_c3d4_app"}' '{}'
manage sizes | grep -q '"name":"shop_c3d4_app"' && fail "drop-database did not remove the database"
expect set-user '{"user":"shop_c3d4_app","databases":[{"name":"shop_a1b2_app","access":"readonly"}]}' '{}'
[ "$(notes shop_c3d4_app "$password" shop_a1b2_app | wc -l)" -eq 1 ] || fail "the user cannot read before drop-user"
echo "ok: drop-database"

expect drop-user '{"user":"shop_c3d4_app"}' '{}'
expect drop-user '{"user":"shop_c3d4_app"}' '{}'
if notes shop_c3d4_app "$password" shop_a1b2_app >/dev/null; then
	fail "a removed user can connect"
fi
echo "ok: drop-user"

refuse create-database '{"name":"shop; db.dropDatabase()"}'
refuse create-database '{"name":"admin"}'
refuse set-user '{"user":"root","password":"Abcdefghij0123456789","databases":[]}'
refuse backup '{}'
echo "ok: refusals"

# The data stays after a restart. The password of the administrator comes from the data
# directory.
"$engine" restart "$name" >/dev/null
wait_ready
[ "$(notes shop_a1b2_app "$password" shop_a1b2_app | wc -l)" -eq 1 ] || fail "the data is not there after a restart"
echo "ok: restart"

# A first start that stopped after it made the administrator: the next start checks the
# password and continues.
"$engine" exec "$name" rm /data/db/cf-setup-complete
"$engine" restart "$name" >/dev/null
wait_ready
"$engine" exec "$name" test -e /data/db/cf-setup-complete || fail "the second first start did not complete"
[ "$(notes shop_a1b2_app "$password" shop_a1b2_app | wc -l)" -eq 1 ] || fail "the data is not there after a second first start"
manage sizes >/dev/null || fail "the administrator cannot connect after a second first start"
echo "ok: a second first start"
echo "All operations of cf-database/1 passed."
