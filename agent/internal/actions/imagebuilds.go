package actions

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"os"
	"path"
	"path/filepath"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"syscall"
	"time"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/gate"
	"github.com/itbm/cloudfactory/agent/internal/quadlet"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// The builds of an image from a Dockerfile (docs/container-images.md#builds-from-a-dockerfile).
//
// A deploy gets the code into a new release, as each deploy does. Then the step "Build" runs
// Buildah in the builder image (images/builder), in the gVisor sandbox of the website, as the
// Unix user of the website, with the limits of the website. Buildah builds the Dockerfile of
// the release, and writes the image to an OCI archive in the home directory of the website
// user. The agent loads the archive into the storage of the website user with the name
// "localhost/cf-build:<release ID>", and the website starts from that image with no stop.
//
// Buildah runs as root in the user namespace of the website user. That user is not root on the
// host: it is the website user. The build container has only the capabilities that Buildah
// needs for the files of the image, and only in the user namespace and in the sandbox.
//
// The storage of Buildah is in the root file system of the build container. gVisor keeps the
// changes of that file system in a file (the "filestore" of the overlay of runsc). The agent
// puts that file in the directory of the website (--runtime-flag=overlay2=root:dir=...), not in
// the home directory of the user, so the disk limit of the website applies to the build: the
// user quota, or the disk image of the website (sitedisk.go). The file has no name, so the
// website and SFTP cannot open it, and it goes when the container stops. Buildah writes the
// image to a temporary directory in its storage before it writes the archive, so the disk limit
// also limits the archive and the image in the storage of the user.
//
// The image of a release stays in the storage of the website user while the panel keeps the
// release, so that the website can go back to the release with its image. Each deploy removes
// the other built images of the user (pruneBuiltImages). A move to a
// different server sends the image that the website runs, and a staging copy gets a copy of
// it. Git runs in the builder image for each website of the runtime "custom", because its own
// image possibly has no Git and no shell.

const (
	// BuiltImageRepository is the name of the images that the agent builds. Each website user
	// has its own storage, so the images of a website are only in the storage of its user.
	BuiltImageRepository = "localhost/cf-build"

	// CopyReleaseCommand is the subcommand of cf-agent that copies a release directory into a
	// private build staging directory confined by os.OpenRoot, refusing escaping symlinks.
	CopyReleaseCommand = "copy-release"

	opBuilderPrepare = "builder.prepare"

	// builtImageArchive is the OCI archive that Buildah writes, in buildFiles.
	builtImageArchive = "image.tar"
	// builtImageIdle is the longest time with no data while the image part of a move arrives.
	// "podman save" writes the full archive to a temporary directory before it sends a byte.
	builtImageIdle = 30 * time.Minute
	// maxBuiltImage is the largest image part of a move for a website with a smaller disk
	// limit (builtImageLimit).
	maxBuiltImage = 64 << 30
	// builderSource is the release in the build container. It is read-only.
	builderSource = "/src"
	// builderOut is the directory of the OCI archive in the build container.
	builderOut = "/out"
)

// builderCapabilities are the capabilities of Buildah in the build container: the changes of
// the owners and of the modes of the files of the image, the user IDs of the RUN lines, and the
// chroot of the isolation "chroot". SETFCAP lets Buildah write the user map of its user
// namespace. The capabilities are only in the user namespace of the website user and in the
// gVisor sandbox (docs/security.md).
var builderCapabilities = []string{"CHOWN", "DAC_OVERRIDE", "FOWNER", "FSETID", "SETFCAP", "SETGID", "SETUID", "SYS_CHROOT"}

// buildScript builds the Dockerfile "$1" with the build context "$2" into the image "$3", and
// writes the image to the OCI archive. The output goes to the standard error, so that the end
// of it is in the error of a build that fails. "host" is the network of the build container,
// which is the network of the sandbox, not of the server.
const buildScript = `set -e
exec 1>&2
buildah bud --network=host --layers=false --file "$1" --tag "$3" "$2"
buildah push --quiet "$3" "oci-archive:` + builderOut + `/` + builtImageArchive + `:$3"`

// imageID is the ID of an image in the storage of Podman.
var imageID = regexp.MustCompile(`^(sha256:)?[0-9a-f]{64}$`)

// builtImageRef gives the name of the image that a deploy builds for a release.
func builtImageRef(releaseID string) string { return BuiltImageRepository + ":" + releaseID }

// isBuiltImage reports whether an image reference is an image that the agent builds.
func isBuiltImage(ref string) bool {
	return strings.HasPrefix(ref, BuiltImageRepository+":") || strings.HasPrefix(ref, BuiltImageRepository+"@")
}

// builtRelease gives the release of a built image, or "" when the reference is not the name of
// a built image.
func builtRelease(ref string) string {
	id, ok := strings.CutPrefix(ref, BuiltImageRepository+":")
	if !ok || validate.ID(id) != nil {
		return ""
	}
	return id
}

// checkBuiltImage checks a website with a built image: the name of the image of a release, the
// runtime "custom", no digest and no sign-in to a registry. The agent never pulls such an image.
func checkBuiltImage(w *agentv1.Website) error {
	if !isBuiltImage(w.GetImage()) {
		return nil
	}
	var errs []error
	if builtRelease(w.GetImage()) == "" {
		errs = append(errs, fmt.Errorf("a built image must have the name %s:<release ID>", BuiltImageRepository))
	}
	if !quadlet.IsCustom(w.GetRuntime()) {
		errs = append(errs, errors.New(`a built image must have the runtime "custom"`))
	}
	if w.GetImageDigest() != "" {
		errs = append(errs, errors.New("a built image has no digest"))
	}
	if w.GetContainerImage() != nil {
		errs = append(errs, errors.New("a built image has no registry"))
	}
	return errors.Join(errs...)
}

// checkImageBuild checks the image build of a deploy. A deploy with no build cannot start the
// website from a built image: its release has no image.
func (d *Deps) checkImageBuild(req *agentv1.DeployRequest) error {
	w, b := req.GetWebsite(), req.GetImageBuild()
	if b == nil {
		if isBuiltImage(w.GetImage()) {
			return errors.New("a deploy with no image build cannot have a built image")
		}
		return nil
	}
	errs := []error{validate.DockerfilePath(b.GetDockerfile()), validate.BuildContext(b.GetContext())}
	if want := builtImageRef(req.GetReleaseId()); w.GetImage() != want {
		errs = append(errs, fmt.Errorf("the image of a deploy with an image build must be %s", want))
	}
	if len(req.GetBuildCommands()) > 0 {
		errs = append(errs, errors.New("a deploy with an image build has no build commands"))
	}
	if d.BuilderImage == "" {
		errs = append(errs, errors.New("this agent has no image builder"))
	}
	return errors.Join(errs...)
}

// checkReleaseImage checks that a built image in a change of the release is the image of that
// release.
func checkReleaseImage(w *agentv1.Website, releaseID string) error {
	if isBuiltImage(w.GetImage()) && builtRelease(w.GetImage()) != releaseID {
		return fmt.Errorf("the image of the release must be %s", builtImageRef(releaseID))
	}
	return nil
}

func (d *Deps) imageBuildRootOps() map[string]gate.Handler {
	return map[string]gate.Handler{
		opBuilderPrepare: none(func(ctx context.Context, _ gate.None) error { return d.prepareBuilder(ctx) }),
	}
}

// prepareBuilder puts the builder image of this agent version in the shared image store, so
// that each website user can start it with no pull. The release signs the image.
func (d *Deps) prepareBuilder(ctx context.Context) error {
	if d.Gate != nil {
		return d.Gate.Call(ctx, opBuilderPrepare, gate.None{}, nil)
	}
	if d.BuilderImage == "" {
		return errors.New("this agent has no image builder")
	}
	if d.Images == nil {
		return errors.New("this server has no shared image store")
	}
	return d.Images.EnsureService(ctx, d.BuilderImage)
}

// gitImage gives the image in which Git runs for a website: the builder image for a website
// of the runtime "custom", and "" (the image of the website) for each other website. A custom
// image possibly has no Git and no shell. An agent with no builder image uses the image of the
// website, as before. prepare gets the builder image.
func (d *Deps) gitImage(w *agentv1.Website, prepare func() error) (string, error) {
	if !quadlet.IsCustom(w.GetRuntime()) || d.BuilderImage == "" {
		return "", nil
	}
	if err := prepare(); err != nil {
		return "", err
	}
	return d.BuilderImage, nil
}

// ensureBuiltImage checks that the storage of the website user has the built image of the
// website. The agent never pulls a built image.
func (d *Deps) ensureBuiltImage(ctx context.Context, w *agentv1.Website) error {
	if _, err := d.Host.Podman(ctx, w.GetUnixUser(), "image", "exists", w.GetImage()); err != nil {
		return fmt.Errorf("the server does not have the image %s of the release. Deploy the website again", w.GetImage())
	}
	return nil
}

// buildFiles is the directory of the OCI archive of a build. It is in the home directory of
// the website user, so the website and SFTP cannot change it.
func (d *Deps) buildFiles(unixUser string) string {
	return filepath.Join(d.Host.Home(unixUser), ".cf-build")
}

// buildSourceDir is the private copy of the release staged for Buildah. It is in the home
// directory of the website user, so neither the running website nor SFTP can swap a symlink
// before or during the build, and shared/ is never visible to the builder.
func (d *Deps) buildSourceDir(unixUser string) string {
	return filepath.Join(d.Host.Home(unixUser), ".cf-build-src")
}

// CopyRelease copies releases/<releaseID> under siteDir into dstDir without following
// symbolic links outside the release. It runs as the Unix user of the website.
func CopyRelease(siteDir, releaseID, dstDir string, maxBytes int64) error {
	if err := validate.ID(releaseID); err != nil {
		return err
	}
	siteRoot, err := os.OpenRoot(siteDir)
	if err != nil {
		return err
	}
	defer siteRoot.Close()
	if fi, err := siteRoot.Lstat(ReleasesDir); err != nil || !fi.IsDir() {
		return errors.New("the releases directory is missing or is not a directory")
	}
	relPath := path.Join(ReleasesDir, releaseID)
	if fi, err := siteRoot.Lstat(relPath); err != nil || !fi.IsDir() {
		return errors.New("the release directory is missing or is not a directory")
	}
	relRoot, err := siteRoot.OpenRoot(relPath)
	if err != nil {
		return err
	}
	defer relRoot.Close()
	dstRoot, err := os.OpenRoot(dstDir)
	if err != nil {
		return err
	}
	defer dstRoot.Close()

	const (
		maxDepth   = 256
		maxEntries = 500_000
	)
	var entries int64
	var copied int64
	var walk func(rel string, depth int) error
	walk = func(rel string, depth int) error {
		if depth > maxDepth {
			return errors.New("the release directory tree is too deep")
		}
		dirName := rel
		if dirName == "" {
			dirName = "."
		}
		f, err := relRoot.OpenFile(dirName, os.O_RDONLY|syscall.O_DIRECTORY|syscall.O_NOFOLLOW, 0)
		if err != nil {
			return err
		}
		list, err := f.ReadDir(-1)
		f.Close()
		if err != nil {
			return err
		}
		for _, entry := range list {
			entries++
			if entries > maxEntries {
				return errors.New("the release has too many files")
			}
			sub := entry.Name()
			if rel != "" {
				sub = rel + "/" + sub
			}
			fi, err := relRoot.Lstat(sub)
			if err != nil {
				return err
			}
			mode := fi.Mode()
			switch {
			case mode.IsDir():
				if err := dstRoot.Mkdir(sub, mode.Perm()|0o700); err != nil {
					return err
				}
				if err := walk(sub, depth+1); err != nil {
					return err
				}
			case mode&os.ModeSymlink != 0:
				target, err := relRoot.Readlink(sub)
				if err != nil {
					return err
				}
				if target == "" || strings.HasPrefix(target, "/") || strings.ContainsRune(target, 0) {
					return fmt.Errorf("the symbolic link %q points outside the release", sub)
				}
				resolved := path.Clean(path.Join(path.Dir(sub), target))
				if resolved == ".." || strings.HasPrefix(resolved, "../") || strings.HasPrefix(resolved, "/") {
					return fmt.Errorf("the symbolic link %q points outside the release", sub)
				}
				if err := dstRoot.Symlink(target, sub); err != nil {
					return err
				}
			case mode.IsRegular():
				in, err := relRoot.OpenFile(sub, os.O_RDONLY|syscall.O_NOFOLLOW, 0)
				if err != nil {
					return err
				}
				stat, err := in.Stat()
				if err != nil {
					in.Close()
					return err
				}
				if !stat.Mode().IsRegular() {
					in.Close()
					continue
				}
				outFile, err := dstRoot.OpenFile(sub, os.O_WRONLY|os.O_CREATE|os.O_EXCL, mode.Perm()|0o600)
				if err != nil {
					in.Close()
					return err
				}
				var r io.Reader = in
				if maxBytes > 0 {
					rem := maxBytes - copied
					if rem < 0 {
						rem = 0
					}
					r = io.LimitReader(in, rem+1)
				}
				n, copyErr := io.Copy(outFile, r)
				in.Close()
				closeErr := outFile.Close()
				if err := errors.Join(copyErr, closeErr); err != nil {
					return err
				}
				copied += n
				if maxBytes > 0 && copied > maxBytes {
					return fmt.Errorf("the release exceeds the size limit of %d bytes", maxBytes)
				}
			}
		}
		return nil
	}
	return walk("", 0)
}

// buildImage builds the image of a release from its Dockerfile, and loads it into the storage
// of the website user. It gives the ID of the image.
func (d *Deps) buildImage(ctx context.Context, w *agentv1.Website, releaseID string, b *agentv1.ImageBuild) (string, error) {
	user := w.GetUnixUser()
	uid, err := d.Host.LookupUID(user)
	if err != nil {
		return "", err
	}
	if err := d.prepareBuilder(ctx); err != nil {
		return "", err
	}
	out := d.buildFiles(user)
	src := d.buildSourceDir(user)
	if _, err := d.asUser(ctx, user, "", "rm", "-rf", "--", out, src); err != nil {
		return "", err
	}
	if _, err := d.asUser(ctx, user, "", "mkdir", "-p", "-m", "0700", "--", out, src); err != nil {
		return "", err
	}
	defer func() {
		if _, err := d.asUser(context.WithoutCancel(ctx), user, "", "rm", "-rf", "--", out, src); err != nil {
			slog.Warn("remove the files of an image build", "website", w.GetId(), "err", err)
		}
	}()
	u := d.unit(w, 0, "")
	maxCopyBytes := w.GetLimits().GetDiskBytes()
	if maxCopyBytes <= 0 {
		maxCopyBytes = maxBuiltImage
	}
	if _, err := d.asUser(ctx, user, "", d.agentBinary(), CopyReleaseCommand, u.SiteDir, releaseID, src, strconv.FormatInt(maxCopyBytes, 10)); err != nil {
		return "", commandError("stage the release for the image build", err)
	}
	limit := orDefault(d.BuildLimit, 20*time.Minute)
	ref := builtImageRef(releaseID)
	// systemd stops the unit, and thus the build container, at the time limit, as for the
	// other build containers (buildFor).
	argv := []string{"env", "XDG_RUNTIME_DIR=/run/user/" + strconv.Itoa(uid), "systemd-run", "--user", "--wait", "--collect", "--pipe", "--quiet", "--expand-environment=no",
		"-p", "RuntimeMaxSec=" + strconv.Itoa(int(limit.Seconds())), "-p", "KillMode=control-group", "-p", "TimeoutStopSec=15"}
	for _, p := range quadlet.LimitProperties(u.Limits) {
		argv = append(argv, "-p", p)
	}
	argv = append(argv, "--", "podman")
	argv = append(argv, strings.Fields(u.Gvisor.GlobalArgs())...)
	// The root file system is not read-only: it has the storage of Buildah. gVisor keeps its
	// changes in a file in the directory of the website, on the disk of the website. The image
	// has no volume for the storage (--image-volume=ignore), so the storage stays in the
	// sandbox.
	argv = append(argv, "--runtime-flag=overlay2=root:dir="+u.SiteDir, "run", "--rm", "--pull=never", "--network=pasta", "--image-volume=ignore", "--cap-drop=all",
		"--cap-add="+strings.Join(builderCapabilities, ","), "--security-opt=no-new-privileges", "--tmpfs=/tmp", "--env=HOME=/tmp",
		"--volume="+src+":"+builderSource+":ro,Z", "--volume="+out+":"+builderOut+":Z",
		"--workdir="+builderSource, d.BuilderImage, "sh", "-c", buildScript, "sh",
		path.Join(builderSource, b.GetDockerfile()), path.Join(builderSource, b.GetContext()), ref)
	runCtx, cancel := context.WithTimeout(ctx, limit+30*time.Second)
	defer cancel()
	if _, err := d.asUser(runCtx, user, "", argv...); err != nil {
		return "", commandError("the image build failed", err)
	}
	if _, err := d.Host.Podman(ctx, user, append(d.loadArgs(), "--input="+filepath.Join(out, builtImageArchive))...); err != nil {
		return "", fmt.Errorf("load the image of the build: %w", err)
	}
	id, err := d.Host.Podman(ctx, user, "image", "inspect", "--format", "{{.Id}}", ref)
	id = strings.TrimSpace(id)
	if err != nil || !imageID.MatchString(id) {
		return "", fmt.Errorf("the storage does not have the image of the build: %v", err)
	}
	return "sha256:" + strings.TrimPrefix(id, "sha256:"), nil
}

// pruneBuiltImages removes each built image of a website user that is not the image of a release
// in keep, and gives the IDs of those releases. The list of the images comes from the storage
// of the user, not from the release directories: the owner can remove or hide a release
// directory, and the image of that release must also go. So the storage has at most an image
// for each release in keep.
func (d *Deps) pruneBuiltImages(ctx context.Context, unixUser string, keep []string) []string {
	out, err := d.Host.Podman(ctx, unixUser, "images", "--format", "{{.Repository}}:{{.Tag}}")
	if err != nil {
		slog.Warn("list the images of the releases", "user", unixUser, "err", err)
		return nil
	}
	var remove []string
	for _, ref := range strings.Fields(out) {
		if id := builtRelease(ref); id != "" && !slices.Contains(keep, id) && !slices.Contains(remove, id) {
			remove = append(remove, id)
		}
	}
	d.removeBuiltImages(ctx, unixUser, remove)
	return remove
}

// removeBuiltImages removes the images of releases from the storage of the website user. An
// error does not stop the job: the image only uses disk space.
func (d *Deps) removeBuiltImages(ctx context.Context, unixUser string, releaseIDs []string) {
	for _, id := range releaseIDs {
		if validate.ID(id) != nil {
			continue
		}
		if _, err := d.Host.Podman(ctx, unixUser, "rmi", "--ignore", builtImageRef(id)); err != nil {
			slog.Warn("remove the image of a release", "user", unixUser, "release", id, "err", err)
		}
	}
}

// podmanArgv gives the command of Podman as a website user, as host.Host.Podman runs it.
func (d *Deps) podmanArgv(unixUser string, args ...string) ([]string, error) {
	uid, err := d.Host.LookupUID(unixUser)
	if err != nil {
		return nil, err
	}
	return append([]string{"runuser", "-u", unixUser, "--", "env", "XDG_RUNTIME_DIR=/run/user/" + strconv.Itoa(uid), "podman"}, args...), nil
}

// loadArgs are the Podman arguments that load an OCI archive, with the signature policy of the
// images of the customers. The policy of the server refuses the archive. The user gets a full
// copy of the image, with no layer of the shared store (ownStorage), so a later save can read
// all the layers. With no more arguments, the archive comes from the standard input.
func (d *Deps) loadArgs() []string {
	return ownStorage(d.Images != nil, "load", "--quiet", "--signature-policy="+d.containerImagePolicy())
}

// saveArgs are the Podman arguments that write a built image to the standard output as an OCI
// archive. The image is in the storage of the user only (loadArgs).
func (d *Deps) saveArgs(ref string) []string {
	return ownStorage(d.Images != nil, "save", "--format", "oci-archive", ref)
}

// copyBuiltImage gives the built image of a website to its staging copy (FR-205). The source
// user saves the image and the user of the copy loads it, so root never reads the image.
func (d *Deps) copyBuiltImage(ctx context.Context, fromID, fromUser string, w *agentv1.Website) error {
	ref := w.GetImage()
	if !isBuiltImage(ref) {
		return nil
	}
	src, err := d.State.Get(fromID)
	if err != nil {
		return err
	}
	if src == nil || src.UnixUser != fromUser || src.Website.GetImage() != ref {
		return fmt.Errorf("the source website does not run the image %s", ref)
	}
	save, err := d.podmanArgv(fromUser, d.saveArgs(ref)...)
	if err != nil {
		return err
	}
	load, err := d.podmanArgv(w.GetUnixUser(), d.loadArgs()...)
	if err != nil {
		return err
	}
	if err := d.Run.Pipe(ctx, save, load); err != nil {
		return fmt.Errorf("copy the image of the website: %w", err)
	}
	return nil
}

// writeBuiltImage writes the built image that a website runs, for a move to a different
// server: the OCI archive from "podman save" as the website user. A website with no built
// image writes nothing.
func (d *Deps) writeBuiltImage(ctx context.Context, w io.Writer, in siteTransferIn) error {
	site, err := d.State.Get(in.WebsiteID)
	if err != nil {
		return err
	}
	if site == nil || site.UnixUser != in.User || !isBuiltImage(site.Website.GetImage()) {
		return nil
	}
	save, err := d.podmanArgv(in.User, d.saveArgs(site.Website.GetImage())...)
	if err != nil {
		return err
	}
	if err := d.Run.Stream(ctx, nil, w, save[0], save[1:]...); err != nil {
		return fmt.Errorf("send the image of the website: %w", err)
	}
	return nil
}

// builtImageLimit is the largest image part of a move of a website: maxBuiltImage, or the disk
// limit of the website when it is larger. The disk limit is not a good limit: a server with no
// disk limits (sitedisk.go) builds an image of any size, and a change of the plan can make the
// disk limit smaller than an image that the website has.
func builtImageLimit(w *agentv1.Website) int64 {
	return max(w.GetLimits().GetDiskBytes(), maxBuiltImage)
}

// readBuiltImage loads the built image of a website that moves to this server, as the website
// user. want is the built image that the website runs, from the job that records the website
// on this server, or "" for a website with no built image. A part that is larger than the limit
// stops the move.
func (d *Deps) readBuiltImage(ctx context.Context, r io.Reader, user, want string, limit int64) error {
	first := make([]byte, 1)
	n, err := io.ReadFull(r, first)
	if errors.Is(err, io.EOF) {
		if want != "" {
			return fmt.Errorf("the old server did not send the image %s of the website", want)
		}
		return nil
	}
	if err != nil {
		return fmt.Errorf("receive the image of the website: %w", err)
	}
	part := &limitedPart{r: io.MultiReader(bytes.NewReader(first[:n]), r), left: limit}
	if want == "" {
		// The old server runs a built image that the panel does not record, for example after
		// a go back that failed after the change. The website runs the image that the panel
		// gives, so this server does not load the part.
		slog.Warn("the old server sent an image for a website that runs no built image", "user", user)
		if _, err := io.Copy(io.Discard, part); err != nil {
			if part.over {
				return errTooLargeImage
			}
			return fmt.Errorf("receive the image of the website: %w", err)
		}
		return nil
	}
	load, err := d.podmanArgv(user, d.loadArgs()...)
	if err != nil {
		return err
	}
	if err := d.Run.Stream(ctx, part, nil, load[0], load[1:]...); err != nil {
		if part.over {
			return errTooLargeImage
		}
		return fmt.Errorf("load the image of the website: %w", err)
	}
	// Podman stops at the end of the archive. The part must also have its last frame.
	if _, err := io.Copy(io.Discard, part); err != nil {
		if part.over {
			return errTooLargeImage
		}
		return fmt.Errorf("receive the image of the website: %w", err)
	}
	if _, err := d.Host.Podman(ctx, user, "image", "exists", want); err != nil {
		return fmt.Errorf("the image part of the move does not have the image %s", want)
	}
	return nil
}

var errTooLargeImage = errors.New("the image of the website is larger than 64 GiB and the disk limit of the website")

// limitedPart reads at most left bytes from r. A read after the limit is an error, so the
// command that reads the part stops.
type limitedPart struct {
	r    io.Reader
	left int64
	over bool
}

func (p *limitedPart) Read(b []byte) (int, error) {
	if p.left <= 0 {
		// The part can end exactly at the limit.
		if n, err := p.r.Read(make([]byte, 1)); n == 0 {
			return 0, err
		}
		p.over = true
		return 0, errTooLargeImage
	}
	if int64(len(b)) > p.left {
		b = b[:p.left]
	}
	n, err := p.r.Read(b)
	p.left -= int64(n)
	return n, err
}
