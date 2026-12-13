package actions

import (
	"context"
	"encoding/binary"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"net"
	"os"
	"os/user"
	"path/filepath"
	"strconv"
	"strings"
	"time"

	"github.com/itbm/cloudfactory/agent/internal/gate"
	"github.com/itbm/cloudfactory/agent/internal/host"
	"github.com/itbm/cloudfactory/agent/internal/panel"
	"github.com/itbm/cloudfactory/agent/internal/quadlet"
	"github.com/itbm/cloudfactory/agent/internal/stalwart"
)

// The virus scan of incoming mail (docs/architecture.md#virus-scan-of-incoming-mail).
//
// The Unix user cf-mail-scan runs clamd and clamav-milter in a gVisor container of the image of
// the malware scanner (quadlet.MailScanUnit). The container reads the signatures of the malware
// scan of the websites, which only cf-scan can write, and the firewall refuses each connection
// that it opens. The mail server sends each message from the internet to the milter, and
// refuses a message with malware. While the scanner does not answer, the mail server asks the
// senders to send again later. A mail cluster has no virus scan: all members share the
// settings of the mail server, so each member would need its own scanner first.

const (
	opMailScanSet = "mail.scan.set"

	mailScanUnit    = "cf-mail-scan.container"
	mailScanService = "cf-mail-scan.service"
	// mailScanReport is the name of the virus scanner in the status report.
	mailScanReport = "mail-virus-scan"
	// mailScanWait is the longest time that the agent waits for the scanner to answer. clamd
	// loads the signatures in about 10 seconds, and in more time on a slow server.
	mailScanWait = 5 * time.Minute
	// mailScanUndoWait is the longest time for the work that puts back the earlier state after
	// a job step that failed (mailScanUndoContext).
	mailScanUndoWait = 2 * time.Minute
	// mailScanReportWait is the longest time that the status report waits for the answer of
	// the milter (mailScanService).
	mailScanReportWait = 3 * time.Second
	// mailScanCheckWait is the longest time for the check of the flag after an undo that
	// failed (addVirusScan).
	mailScanCheckWait = 10 * time.Second
)

type mailScanIn struct {
	Enable bool
	// Undo is true for the removal after a first start that failed (removeMailScan).
	Undo bool
}

var (
	// errMailScanCluster is the error of the virus scan on a member of a mail cluster.
	errMailScanCluster = errors.New("a mail cluster has no virus scan")
	// errMailScanNotReady is the error of a scanner that does not answer in time
	// (mailScanReady).
	errMailScanNotReady = errors.New("the virus scanner does not answer")
	// errMailScanStaysOn is the error of a job that cannot turn on the virus scan, and then
	// cannot remove the milter from the mail server.
	errMailScanStaysOn = errors.New("the virus scan stays on, because the agent cannot remove the scanner from the mail server. To turn off the virus scan, save the mail settings again with the virus scan off")
	// errMailScanNotStopped is the error of a job that cannot turn on the virus scan, and then
	// cannot stop the scanner. The flag stays, so RefreshMail can give the mail server the
	// milter again.
	errMailScanNotStopped = errors.New("the agent cannot stop the virus scanner, so the virus scan can turn on again when the agent starts. To remove the scanner, save the mail settings again with the virus scan off")
	// errMailScanNoScan is the error of a job that cannot turn off the virus scan, and then
	// cannot start the scanner again. The mail server has no milter.
	errMailScanNoScan = errors.New("the mail server now accepts mail from the internet with no virus scan. To turn off the virus scan, save the mail settings again with the virus scan off")
)

// mailScanFlag exists while the virus scan is on. Root owns it.
func (d *Deps) mailScanFlag() string { return filepath.Join(d.mailConfigDir(), "virus-scan") }

func (d *Deps) mailScanRootOps() map[string]gate.Handler {
	return map[string]gate.Handler{
		opMailScanSet: gate.Op(func(ctx context.Context, in mailScanIn) (bool, error) {
			return d.callMailScan(ctx, in)
		}),
	}
}

// setMailScan makes the virus scanner, or with enable false, removes it. It gives true when
// the unit changed: the container must start again. The worker starts the container.
func (d *Deps) setMailScan(ctx context.Context, enable bool) (changed bool, err error) {
	return d.callMailScan(ctx, mailScanIn{Enable: enable})
}

// undoMailScan removes the scanner after a first start that failed (removeMailScan).
func (d *Deps) undoMailScan(ctx context.Context) error {
	_, err := d.callMailScan(ctx, mailScanIn{Undo: true})
	return err
}

// callMailScan does the work of setMailScan and undoMailScan in the root helper.
func (d *Deps) callMailScan(ctx context.Context, in mailScanIn) (changed bool, err error) {
	if d.Gate != nil {
		err = d.Gate.Call(ctx, opMailScanSet, in, &changed)
		return changed, err
	}
	switch {
	case in.Undo:
		return false, d.removeMailScan(ctx, true)
	case !in.Enable:
		return false, d.removeMailScan(ctx, false)
	}
	return d.prepareMailScan(ctx)
}

// prepareMailScan makes the Unix user of the scanner, gives it the image of the malware
// scanner, and writes its unit and the flag. Then the firewall lets the mail server connect to
// the scanner. The root helper makes the unit from its own settings.
func (d *Deps) prepareMailScan(ctx context.Context) (bool, error) {
	if d.ScanImage == "" {
		return false, errors.New("this agent has no malware scanner image")
	}
	info, err := d.mailInfo(ctx)
	if err != nil {
		return false, err
	}
	if info.Hostname == "" {
		return false, ErrNoMail
	}
	if info.Cluster != nil {
		return false, errMailScanCluster
	}
	// The directory of the signatures.
	if _, err := d.prepareScan(ctx); err != nil {
		return false, err
	}
	// The home directory is /var/lib/cf-mail-scan.
	if err := d.Host.EnsureServiceUser(ctx, host.MailScanUser, ""); err != nil {
		return false, err
	}
	if err := d.pullMailScanImage(ctx); err != nil {
		return false, err
	}
	unit := quadlet.MailScanUnit(quadlet.MailScan{Image: d.ScanImage, Gvisor: d.runtime(), SignatureDir: d.scanSignatureDir()})
	changed, err := d.Host.WriteUnit(host.MailScanUser, mailScanUnit, unit)
	if err != nil {
		return false, err
	}
	if _, err := host.WriteFile(d.mailScanFlag(), "on\n", 0o644); err != nil {
		return false, err
	}
	return changed, d.openMailPorts(ctx)
}

// pullMailScanImage puts the image of the malware scanner in the image store of the Unix user
// of the virus scanner. Podman examines the signature of the image.
//
// While the virus scan is on, the firewall refuses each connection of that user, also a pull.
// Thus, for a new image, the scanner stops, and the firewall has the rules with no scanner
// during the pull. The mail server then asks the senders to send again later. After a pull
// that failed, the scanner starts again with the image that it has.
func (d *Deps) pullMailScanImage(ctx context.Context) error {
	if _, err := d.Host.Podman(ctx, host.MailScanUser, "image", "exists", d.ScanImage); err == nil {
		return nil
	}
	_, err := os.Stat(d.mailScanFlag())
	on := err == nil
	if on {
		if err := d.stopMailScan(ctx); err != nil {
			return err
		}
		if err := d.loadMailFirewall(ctx, false); err != nil {
			return err
		}
	}
	_, err = d.Host.Podman(ctx, host.MailScanUser, "pull", "--quiet", d.ScanImage)
	if err == nil || !on {
		return err
	}
	if fwErr := d.loadMailFirewall(ctx, true); fwErr != nil {
		return errors.Join(err, fwErr)
	}
	_, startErr := d.Host.Systemctl(ctx, host.MailScanUser, "start", mailScanService)
	return errors.Join(err, startErr)
}

// stopMailScan stops the container of the scanner. A unit that systemd has not loaded has no
// container.
func (d *Deps) stopMailScan(ctx context.Context) error {
	_, err := d.Host.Systemctl(ctx, host.MailScanUser, "stop", mailScanService)
	if err != nil && strings.Contains(err.Error(), "not loaded") {
		return nil
	}
	return err
}

// removeMailScan stops the scanner and removes its unit. Then it removes the rules of the
// scanner from the firewall, and the flag last. Thus after an error, the flag stays: the
// virus scan is not off (removeVirusScan). The Unix user and its image stay, so that the
// scanner can start again with no pull. It is safe to run it again.
//
// With undo, the removal is after a first start that failed (addVirusScan). The mail server has
// no milter, and the panel shows the virus scan as off. Thus the flag goes as soon as the
// scanner stops and its unit is gone: with no flag, RefreshMail does not turn on the virus scan
// again, and with no unit, systemd does not start the scanner at the next boot. Rules of the
// scanner that stay in the firewall do no harm, and the next load of the firewall removes them.
func (d *Deps) removeMailScan(ctx context.Context, undo bool) error {
	dir, err := d.Host.UnitDir(host.MailScanUser)
	var unknown user.UnknownUserError
	switch {
	case errors.As(err, &unknown):
		// No Unix user: the virus scan was never on.
	case err != nil:
		return err
	default:
		if err := d.stopMailScan(ctx); err != nil {
			return err
		}
		_, err := os.Stat(filepath.Join(dir, mailScanUnit))
		unit := err == nil
		if unit {
			if err := d.Host.RemoveUnit(host.MailScanUser, mailScanUnit); err != nil {
				return err
			}
		}
		if undo {
			if err := d.removeMailScanFlag(); err != nil {
				return err
			}
		}
		if unit {
			if _, err := d.Host.Systemctl(ctx, host.MailScanUser, "daemon-reload"); err != nil {
				return err
			}
		}
	}
	if err := d.loadMailFirewall(ctx, false); err != nil {
		return err
	}
	return d.removeMailScanFlag()
}

// removeMailScanFlag removes the flag of the virus scan. A flag that is not there is not an
// error.
func (d *Deps) removeMailScanFlag() error {
	if err := os.Remove(d.mailScanFlag()); err != nil && !os.IsNotExist(err) {
		return err
	}
	return nil
}

// mailScanOutput gives the rules of MailFirewall in the chain output for the virus scanner:
//
//   - only root and the mail server can connect to the scanner. The firewall of the installer
//     also lets the edge proxy connect to the ports of the service address, so this rule
//     refuses it. The rule of the set service_access accepts the mail server before this rule;
//   - the scanner opens no connection. It only answers the mail server.
func mailScanOutput(scanUID int) string {
	if scanUID <= 0 {
		return ""
	}
	return fmt.Sprintf("    ct state new ip daddr %s tcp dport %d meta skuid != 0 jump refuse\n", quadlet.ServiceAddress, quadlet.MailScanPort) +
		"    ct state new meta skuid " + strconv.Itoa(scanUID) + " jump refuse\n"
}

// mailScanAccess gives the line of MailFirewall that lets the mail server (uid) connect to the
// port of the virus scanner on the service address. The installer declares the set
// service_access in its table, so the line is after the table of this file.
func mailScanAccess(uid, scanUID int) string {
	if scanUID <= 0 {
		return ""
	}
	return fmt.Sprintf("add element inet cloudfactory service_access { %d . %d }\n", uid, quadlet.MailScanPort)
}

// setVirusScan is the job step "Set virus scan". With on, the scanner starts before the mail
// server sends mail to it. With off, the mail server stops to send mail to the scanner before
// the scanner stops. Thus no message waits for a scanner that does not operate.
//
// After a job that failed, the panel shows the virus scan as before the job. Thus a step that
// fails puts back the earlier state when it can.
func (d *Deps) setVirusScan(ctx context.Context, on bool) error {
	// RefreshMail changes the scanner and the milter too (refreshMailScan).
	d.mailScanMu.Lock()
	defer d.mailScanMu.Unlock()
	info, err := d.mailInfo(ctx)
	if err != nil {
		return err
	}
	if info.Hostname == "" {
		return ErrNoMail
	}
	c := d.mailClientFor(info.Password)
	switch {
	case !on:
		return d.removeVirusScan(ctx, c)
	case info.Cluster != nil:
		return errMailScanCluster
	case info.VirusScan:
		return d.repairVirusScan(ctx, c)
	}
	return d.addVirusScan(ctx, c)
}

// addVirusScan turns on the virus scan. When it fails, it removes the scanner again, so that
// the server agrees with the panel. When the agent cannot remove the milter from the mail
// server, the scanner and the flag stay: the mail server must not send mail to a scanner that
// is not there. When the agent cannot stop the scanner, the flag stays too, and the error
// tells the administrator.
func (d *Deps) addVirusScan(ctx context.Context, c *stalwart.Client) error {
	err := d.startMailScan(ctx)
	// started is true when the mail server can have the milter, also after an error.
	started := err == nil
	if started {
		if err = c.SetVirusScan(ctx, quadlet.ServiceAddress, quadlet.MailScanPort, true); err == nil {
			return nil
		}
	}
	undo, cancel := mailScanUndoContext(ctx)
	defer cancel()
	if started {
		if offErr := c.SetVirusScan(undo, quadlet.ServiceAddress, quadlet.MailScanPort, false); offErr != nil {
			return errors.Join(err, offErr, errMailScanStaysOn)
		}
	}
	removeErr := d.undoMailScan(undo)
	if removeErr != nil {
		// The time of the undo context can be over. Thus the flag check has its own time.
		check, cancelCheck := context.WithTimeout(context.WithoutCancel(ctx), mailScanCheckWait)
		info, infoErr := d.mailInfo(check)
		cancelCheck()
		if infoErr != nil || info.VirusScan {
			return errors.Join(err, removeErr, infoErr, errMailScanNotStopped)
		}
	}
	return errors.Join(err, removeErr)
}

// repairVirusScan is the step with the virus scan already on. It makes the scanner of this
// agent version and gives the mail server the milter. A scanner that does not answer in time
// does not stop the step, so that a fault of the scanner does not stop each change of the
// mail settings. The status report shows a scanner that does not answer (mailScanService), and
// the milter stays: the mail server asks the senders to send again later.
func (d *Deps) repairVirusScan(ctx context.Context, c *stalwart.Client) error {
	err := d.startMailScan(ctx)
	if errors.Is(err, errMailScanNotReady) {
		slog.Warn("the virus scan of incoming mail does not operate", "err", err)
		err = nil
	}
	return errors.Join(err, c.SetVirusScan(ctx, quadlet.ServiceAddress, quadlet.MailScanPort, true))
}

// removeVirusScan removes the milter from the mail server, and then the scanner. After a job
// that failed, the panel shows the virus scan as on. Thus when the removal of the scanner
// fails and the flag stays, the scanner starts again and the mail server gets the milter
// again, so that the server agrees with the panel. As in RefreshMail, the agent does not wait
// for the answer of the scanner: until it answers, the mail server asks the senders to send
// again later. When the scanner cannot start again, the mail server has no milter, and the
// error tells the administrator.
func (d *Deps) removeVirusScan(ctx context.Context, c *stalwart.Client) error {
	if err := c.SetVirusScan(ctx, quadlet.ServiceAddress, quadlet.MailScanPort, false); err != nil {
		return err
	}
	_, err := d.setMailScan(ctx, false)
	if err == nil {
		return nil
	}
	undo, cancel := mailScanUndoContext(ctx)
	defer cancel()
	info, infoErr := d.mailInfo(undo)
	if infoErr != nil || !info.VirusScan {
		return errors.Join(err, infoErr)
	}
	if runErr := d.runMailScan(undo); runErr != nil {
		return errors.Join(err, runErr, errMailScanNoScan)
	}
	if milterErr := c.SetVirusScan(undo, quadlet.ServiceAddress, quadlet.MailScanPort, true); milterErr != nil {
		return errors.Join(err, milterErr, errMailScanNoScan)
	}
	return err
}

// mailScanUndoContext gives the context for the work that puts back the earlier state after a
// job step that failed. The work goes on after the end of the job, also after the time limit
// of the job, for mailScanUndoWait.
func mailScanUndoContext(ctx context.Context) (context.Context, context.CancelFunc) {
	return context.WithTimeout(context.WithoutCancel(ctx), mailScanUndoWait)
}

// startMailScan makes the scanner and starts it. clamd does not start with no signatures, so
// the signatures come first.
func (d *Deps) startMailScan(ctx context.Context) error {
	if d.ScanImage == "" {
		return errors.New("this agent has no malware scanner image")
	}
	if err := d.updateSignatures(ctx); err != nil {
		return err
	}
	if err := d.runMailScan(ctx); err != nil {
		return err
	}
	return d.mailScanReady(ctx)
}

// runMailScan makes the scanner and starts it. It does not wait for the answer of the scanner.
func (d *Deps) runMailScan(ctx context.Context) error {
	changed, err := d.setMailScan(ctx, true)
	if err != nil {
		return err
	}
	// The root helper pulled the image (pullMailScanImage). The worker cannot pull it, because
	// the firewall refuses the connections of the scanner user.
	if _, err := d.Host.Podman(ctx, host.MailScanUser, "image", "exists", d.ScanImage); err != nil {
		return fmt.Errorf("the virus scanner has no image: %w", err)
	}
	verb := "start"
	if changed {
		if _, err := d.Host.Systemctl(ctx, host.MailScanUser, "daemon-reload"); err != nil {
			return err
		}
		verb = "restart"
	}
	_, err = d.Host.Systemctl(ctx, host.MailScanUser, verb, mailScanService)
	return err
}

// mailScanReady waits until the milter of the scanner answers. A scanner that does not answer
// in time gives errMailScanNotReady.
func (d *Deps) mailScanReady(ctx context.Context) error {
	deadline := time.Now().Add(orDefault(d.ReadyTimeout, mailScanWait))
	for {
		err := mailScanProbe(ctx, d)
		if err == nil {
			return nil
		}
		if time.Now().After(deadline) {
			return fmt.Errorf("%w (%w). To see the cause, run on the server: journalctl _SYSTEMD_USER_UNIT=%s -n 50", errMailScanNotReady, err, mailScanService)
		}
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-time.After(2 * time.Second):
		}
	}
}

// mailScanProbe checks that the milter of the scanner answers. Tests replace it.
var mailScanProbe = func(ctx context.Context, d *Deps) error { return d.milterAnswers(ctx) }

// milterAnswers opens a milter session with the scanner, as the mail server does, and ends it.
// pasta accepts a connection on the port also when nothing in the container listens, so only
// an answer shows that clamav-milter operates. The start script of the image starts
// clamav-milter when clamd is ready.
func (d *Deps) milterAnswers(ctx context.Context) error {
	ctx, cancel := context.WithTimeout(ctx, 10*time.Second)
	defer cancel()
	conn, err := d.DialLocal(ctx, net.JoinHostPort(quadlet.ServiceAddress, strconv.Itoa(quadlet.MailScanPort)))
	if err != nil {
		return err
	}
	defer conn.Close()
	// The time limit of the caller also applies to the session, for example the limit of the
	// status report (mailScanReportWait).
	deadline, _ := ctx.Deadline()
	_ = conn.SetDeadline(deadline)
	return milterHandshake(conn)
}

// The values of the option negotiation of the milter protocol: version 6, all actions and all
// protocol steps of that version. The milter selects the ones that it uses.
const (
	milterVersion = 6
	milterActions = 0x1ff
	milterSteps   = 0x1fffff
	// milterMaxAnswer is the largest answer to the option negotiation that the agent reads.
	milterMaxAnswer = 1 << 16
)

// milterHandshake sends the option negotiation (SMFIC_OPTNEG) of the milter protocol, reads the
// answer of the milter, and ends the session (SMFIC_QUIT). Each message of the protocol has a
// length of 4 bytes, a command byte and its data.
func milterHandshake(conn io.ReadWriter) error {
	negotiate := make([]byte, 17)
	binary.BigEndian.PutUint32(negotiate[0:], 13)
	negotiate[4] = 'O'
	binary.BigEndian.PutUint32(negotiate[5:], milterVersion)
	binary.BigEndian.PutUint32(negotiate[9:], milterActions)
	binary.BigEndian.PutUint32(negotiate[13:], milterSteps)
	if _, err := conn.Write(negotiate); err != nil {
		return err
	}
	head := make([]byte, 5)
	if _, err := io.ReadFull(conn, head); err != nil {
		return fmt.Errorf("the milter gave no answer: %w", err)
	}
	size := binary.BigEndian.Uint32(head)
	if head[4] != 'O' || size < 13 || size > milterMaxAnswer {
		return fmt.Errorf("the answer is not an option negotiation of the milter protocol (command %q, length %d)", head[4], size)
	}
	if _, err := io.CopyN(io.Discard, conn, int64(size-1)); err != nil {
		return fmt.Errorf("the answer of the milter is not complete: %w", err)
	}
	_, _ = conn.Write([]byte{0, 0, 0, 1, 'Q'})
	return nil
}

// refreshMailScan starts the scanner while the virus scan is on. Then it gives the mail server
// the milter of the scanner, or removes a milter with no scanner. A scanner that does not
// start keeps its milter: the mail server then asks the senders to send again later.
//
// A job step "Set virus scan" can change the virus scan while RefreshMail operates. Thus
// refreshMailScan has the lock of the step, and reads the flag only when it has the lock.
func (d *Deps) refreshMailScan(ctx context.Context) error {
	d.mailScanMu.Lock()
	defer d.mailScanMu.Unlock()
	info, err := d.mailInfo(ctx)
	if err != nil || info.Hostname == "" {
		return err
	}
	if info.VirusScan {
		err = d.startMailScan(ctx)
	}
	return errors.Join(err, d.mailClientFor(info.Password).SetVirusScan(ctx, quadlet.ServiceAddress, quadlet.MailScanPort, info.VirusScan))
}

// UpdateMailSignatures updates the signatures of the virus scanner while the virus scan is on.
// clamd finds the new signatures by itself. The agent calls it every 3 hours.
func (d *Deps) UpdateMailSignatures(ctx context.Context) {
	info, err := d.mailInfo(ctx)
	if err != nil || !info.VirusScan {
		return
	}
	if err := d.updateSignatures(ctx); err != nil {
		slog.Error("update the signatures of the virus scan of incoming mail", "err", err)
	}
}

// mailScanService reports the virus scanner while the virus scan is on. It is not optional:
// while the scanner does not operate, the mail server accepts no mail from the internet.
//
// systemd shows the container as active as soon as it runs, also while clamd loads the
// signatures. Thus only an answer of the milter shows that the scanner operates.
// clamav-milter answers also while clamd loads new signatures.
func (d *Deps) mailScanService(ctx context.Context) (panel.Service, bool) {
	info, err := d.mailInfo(ctx)
	if err != nil || !info.VirusScan {
		return panel.Service{}, false
	}
	running := panel.Service{Name: mailScanReport, State: "running"}
	if out, err := d.Host.Systemctl(ctx, host.MailScanUser, "is-active", mailScanService); err == nil && strings.TrimSpace(out) == "active" {
		probe, cancel := context.WithTimeout(ctx, mailScanReportWait)
		err := mailScanProbe(probe, d)
		cancel()
		if err == nil {
			return running, true
		}
	}
	return panel.Service{Name: mailScanReport, State: "stopped",
		Detail: "The virus scan of incoming mail does not operate. Until it operates, the mail server can ask senders to try again later. To see the cause, run on the server: journalctl _SYSTEMD_USER_UNIT=" + mailScanService + " -n 50"}, true
}
