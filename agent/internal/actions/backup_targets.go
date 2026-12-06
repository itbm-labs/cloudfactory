package actions

import (
	"context"
	"errors"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"time"

	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// The backup targets with SSH: an SFTP server, for example a storage box.
//
// restic opens an SFTP target with ssh. The panel sends the private key and the known hosts
// of the SFTP server with the credentials of the backup target. They are not environment
// variables of restic. For each restic command, the root helper writes them to a new
// directory that only root can read, and removes the directory after the command. restic
// gets one fixed set of ssh options (sftpArgs): the key, the known hosts, no configuration
// file and no questions. The worker cannot give ssh other options, for example a proxy
// command, and ssh does not use the keys or the configuration of root.

// The names of the operations of the root helper for the SSH files.
const (
	opResticSSHOpen  = "restic.sshOpen"
	opResticSSHClose = "restic.sshClose"
)

// The names of the SSH credentials of an SFTP target.
const (
	sftpPrivateKey = "SFTP_PRIVATE_KEY"
	sftpKnownHosts = "SFTP_KNOWN_HOSTS"
)

// sftpKey is the SSH key of an SFTP target and the public keys of the SFTP server.
type sftpKey struct {
	privateKey, knownHosts string
}

// isSFTP is true for the target of an SFTP server.
func isSFTP(target string) bool { return strings.HasPrefix(target, "sftp:") }

// splitCredentials divides the credentials of a backup target into the environment variables
// of restic and the SSH key of an SFTP target. A target that is not an SFTP server does not
// use an SSH key: the agent does not write it to a file.
func splitCredentials(target string, creds map[string]string) (map[string]string, *sftpKey, error) {
	env := make(map[string]string, len(creds))
	var key sftpKey
	for k, v := range creds {
		switch k {
		case sftpPrivateKey:
			key.privateKey = v
		case sftpKnownHosts:
			key.knownHosts = v
		default:
			env[k] = v
		}
	}
	if !isSFTP(target) {
		return env, nil, nil
	}
	if key.privateKey == "" || key.knownHosts == "" {
		return nil, nil, errors.New("an SFTP backup target needs the private SSH key and the known hosts of the SFTP server; an administrator sets them in Backups")
	}
	if err := errors.Join(validate.SSHPrivateKey(key.privateKey), validate.SSHKnownHosts(key.knownHosts)); err != nil {
		return nil, nil, err
	}
	return env, &key, nil
}

// sshFilesDir holds the SSH files of the restic commands. Only root can open it.
func (d *Deps) sshFilesDir() string { return filepath.Join(d.DataDir, "restic-ssh") }

// sshCommandDir is the directory of the SSH files of one restic command.
func (d *Deps) sshCommandDir(id string) string { return filepath.Join(d.sshFilesDir(), id) }

var sshCommandID = regexp.MustCompile(`^[0-9a-f]{32}$`)

// sftpArgs are the arguments of ssh for an SFTP target (the restic option "sftp.args"). ssh
// reads no configuration file and no key of root, does not ask questions, and accepts only a
// host key in the known hosts of the target.
func sftpArgs(dir string) string {
	return strings.Join([]string{
		"-F", "/dev/null",
		"-i", filepath.Join(dir, "key"),
		"-o", "IdentitiesOnly=yes",
		"-o", "UserKnownHostsFile=" + filepath.Join(dir, "known_hosts"),
		"-o", "GlobalKnownHostsFile=/dev/null",
		"-o", "StrictHostKeyChecking=yes",
		"-o", "BatchMode=yes",
		"-o", "ServerAliveInterval=60",
	}, " ")
}

// sftpArgsDir gives the directory of the SSH files in the restic option "sftp.args=…", when
// the option is exactly the option of the agent for one restic command.
func (d *Deps) sftpArgsDir(option string) (string, bool) {
	args, ok := strings.CutPrefix(option, "sftp.args=")
	if !ok {
		return "", false
	}
	fields := strings.Fields(args)
	if len(fields) < 4 || fields[2] != "-i" {
		return "", false
	}
	id := filepath.Base(filepath.Dir(fields[3]))
	if !sshCommandID.MatchString(id) || args != sftpArgs(d.sshCommandDir(id)) {
		return "", false
	}
	return d.sshCommandDir(id), true
}

// openSSH writes the SSH files of a restic command on an SFTP target. done removes them. A
// target with no SSH key needs no files.
func (d *Deps) openSSH(ctx context.Context, r repo) (repo, func(), error) {
	if r.ssh == nil {
		return r, func() {}, nil
	}
	id := randomHex(32)
	if err := d.writeSSHFiles(ctx, resticSSHIn{ID: id, PrivateKey: r.ssh.privateKey, KnownHosts: r.ssh.knownHosts}); err != nil {
		return r, nil, err
	}
	r.sshDir = d.sshCommandDir(id)
	return r, func() { _ = d.removeSSHFiles(context.WithoutCancel(ctx), id) }, nil
}

// resticSSHIn are the SSH files of one restic command (the operations restic.sshOpen and
// restic.sshClose).
type resticSSHIn struct {
	ID, PrivateKey, KnownHosts string
}

// sshFilesMaxAge is the age of the SSH files of a command that did not remove them, for
// example after a restart of the agent. The next command removes them.
const sshFilesMaxAge = 7 * 24 * time.Hour

// writeSSHFiles writes the private key and the known hosts of an SFTP target to a new
// directory for one restic command.
func (d *Deps) writeSSHFiles(ctx context.Context, in resticSSHIn) error {
	if d.Gate != nil {
		return d.Gate.Call(ctx, opResticSSHOpen, in, nil)
	}
	if !sshCommandID.MatchString(in.ID) {
		return errors.New("the ID of the SSH files is not valid")
	}
	if err := errors.Join(validate.SSHPrivateKey(in.PrivateKey), validate.SSHKnownHosts(in.KnownHosts)); err != nil {
		return err
	}
	base := d.sshFilesDir()
	if err := os.MkdirAll(base, 0o700); err != nil {
		return err
	}
	if err := os.Chmod(base, 0o700); err != nil {
		return err
	}
	if entries, err := os.ReadDir(base); err == nil {
		for _, e := range entries {
			if info, err := e.Info(); err == nil && time.Since(info.ModTime()) > sshFilesMaxAge && sshCommandID.MatchString(e.Name()) {
				_ = os.RemoveAll(filepath.Join(base, e.Name()))
			}
		}
	}
	dir := d.sshCommandDir(in.ID)
	if err := os.Mkdir(dir, 0o700); err != nil {
		return err
	}
	// ssh refuses a key with no line feed at the end.
	key := in.PrivateKey
	if !strings.HasSuffix(key, "\n") {
		key += "\n"
	}
	known := in.KnownHosts
	if !strings.HasSuffix(known, "\n") {
		known += "\n"
	}
	if err := os.WriteFile(filepath.Join(dir, "key"), []byte(key), 0o600); err != nil {
		_ = os.RemoveAll(dir)
		return err
	}
	if err := os.WriteFile(filepath.Join(dir, "known_hosts"), []byte(known), 0o600); err != nil {
		_ = os.RemoveAll(dir)
		return err
	}
	return nil
}

// removeSSHFiles removes the SSH files of one restic command.
func (d *Deps) removeSSHFiles(ctx context.Context, id string) error {
	if d.Gate != nil {
		return d.Gate.Call(ctx, opResticSSHClose, resticSSHIn{ID: id}, nil)
	}
	if !sshCommandID.MatchString(id) {
		return errors.New("the ID of the SSH files is not valid")
	}
	return os.RemoveAll(d.sshCommandDir(id))
}
