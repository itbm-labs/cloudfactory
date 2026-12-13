package actions

import (
	"context"
	"encoding/base64"
	"encoding/json"
	"errors"
	"log/slog"
	"path/filepath"
	"slices"
	"strings"

	"google.golang.org/protobuf/proto"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/quadlet"
	"github.com/itbm/cloudfactory/agent/internal/validate"
)

// The container images of the customers (docs/container-images.md).
//
// A customer gives an image from a registry, and the panel pins it by its digest. The agent
// pulls the image as the Unix user of the website, by the digest only, into the storage of that
// user. The image never goes into the shared image store, so other customers never see it.
//
// The signature policy of the server (/etc/containers/policy.json) refuses each image with no
// signature of the release key or of the key of a pack. The image of a customer has no such
// signature, so its pull uses a different policy file that accepts an image with no signature.
// The pull is by digest, so the server gets the image that the customer selected and no other.
// The container then runs as each other custom image: in the gVisor sandbox, as the Unix user
// of the website, with no capabilities, a read-only root file system and the limits of the
// website.

const (
	// DefaultContainerImagePolicy is the signature policy of the pulls of the images of the
	// customers. The installer writes it. Root owns it, so a website user cannot change it.
	DefaultContainerImagePolicy = "/etc/cloudfactory/container-images-policy.json"
	// registryAuthFile is the file with the sign-in to a private registry, in registryFiles.
	registryAuthFile = "auth.json"
)

func (d *Deps) containerImagePolicy() string {
	if d.ContainerImagePolicy != "" {
		return d.ContainerImagePolicy
	}
	return DefaultContainerImagePolicy
}

// registryFiles is the directory of the sign-in file of a pull. It is in the home directory of
// the website user, so the website and SFTP cannot read it. Only the website user can read it.
func (d *Deps) registryFiles(unixUser string) string {
	return filepath.Join(d.Host.Home(unixUser), ".cf-registry")
}

// checkContainerImage checks the image of a customer: the runtime "custom", a digest, and a
// valid sign-in when the registry is private.
func checkContainerImage(w *agentv1.Website) error {
	// A built image of the website (imagebuilds.go).
	if isBuiltImage(w.GetImage()) {
		return checkBuiltImage(w)
	}
	ci := w.GetContainerImage()
	if ci == nil {
		return nil
	}
	var errs []error
	if !quadlet.IsCustom(w.GetRuntime()) {
		errs = append(errs, errors.New(`the image of a customer must have the runtime "custom"`))
	}
	if w.GetImageDigest() == "" {
		errs = append(errs, errors.New("the image of a customer must have a digest"))
	}
	if ci.GetUsername() != "" || ci.GetPassword() != "" {
		errs = append(errs, validate.RegistryUser(ci.GetUsername()), validate.RegistryPassword(ci.GetPassword()))
	}
	return errors.Join(errs...)
}

// pullContainerImage pulls the image of a customer by its digest, as the Unix user of the
// website. The sign-in to a private registry goes to a file that only the website user can
// read, and the agent removes the file after the pull.
func (d *Deps) pullContainerImage(ctx context.Context, w *agentv1.Website) error {
	user := w.GetUnixUser()
	var authFile string
	if ci := w.GetContainerImage(); ci.GetUsername() != "" {
		auth, err := registryAuth(w.GetImage(), ci.GetUsername(), ci.GetPassword())
		if err != nil {
			return err
		}
		if authFile, err = d.writeUserFile(ctx, user, d.registryFiles(user), registryAuthFile, auth); err != nil {
			return err
		}
		defer func() {
			if _, err := d.asUser(context.WithoutCancel(ctx), user, "", "rm", "-f", "--", authFile); err != nil {
				slog.Warn("remove the sign-in file of a registry", "user", user, "err", err)
			}
		}()
	}
	_, err := d.Host.Podman(ctx, user, containerPull(d.Images != nil, imageRef(w), d.containerImagePolicy(), authFile)...)
	return err
}

// containerPull gives the Podman arguments for the pull of the image of a customer: the pull
// of a website user (userPull) with the signature policy of the images of the customers, and
// the sign-in file of a private registry.
func containerPull(sharedStore bool, ref, policy, authFile string) []string {
	args := userPull(sharedStore, ref)
	options := []string{"--signature-policy=" + policy}
	if authFile != "" {
		options = append(options, "--authfile="+authFile)
	}
	// The reference is the last argument.
	return slices.Concat(args[:len(args)-1], options, args[len(args)-1:])
}

// registryAuth gives the content of a sign-in file of Podman for the registry of an image.
// The registry is the host name at the start of the reference, for example "ghcr.io".
func registryAuth(image, username, password string) (string, error) {
	registry, _, ok := strings.Cut(image, "/")
	if !ok || registry == "" {
		return "", errors.New("the image reference has no registry")
	}
	b, err := json.Marshal(map[string]any{"auths": map[string]any{
		registry: map[string]string{"auth": base64.StdEncoding.EncodeToString([]byte(username + ":" + password))},
	}})
	return string(b), err
}

// withoutRegistryLogin gives the website with no sign-in to a registry, for the state of the
// agent. The state keeps that the image is an image of a customer, but not the secrets.
func withoutRegistryLogin(w *agentv1.Website) *agentv1.Website {
	if ci := w.GetContainerImage(); ci.GetUsername() == "" && ci.GetPassword() == "" {
		return w
	}
	c := proto.Clone(w).(*agentv1.Website)
	c.ContainerImage = &agentv1.ContainerImage{}
	return c
}
