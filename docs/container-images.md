# Container images of the customers

A customer can run a website from a container image of its own, for example an image that
its CI pipeline pushes to GitHub Packages. This document tells you how to add an image, how
the panel keeps the image safe, and what the operator must know.

The plan switch **Own container images** (`container_images`) permits this feature. It is off
by default. An administrator turns it on for a plan on the **Plans** page. For a customer of a
reseller, the plan of each reseller above the customer must also have the switch.

When the administrator turns the switch off, the websites keep the image that they run. The
customer can then only change the name of an image, or remove it.

## What the panel does with an image

1. The customer gives the image reference and a tag, for example `ghcr.io/acme/shop` and
   `1.4`.
2. The panel asks the registry for the digest of the tag. It pins the image to that digest.
3. A website of the customer runs the image. The agent pulls the image by its digest only, as
   the Unix user of the website, into the storage of that user.
4. The container runs as each other custom image: in the gVisor sandbox, as the Unix user of
   the website, with no capabilities, a read-only root file system and the limits of the plan.

The image never goes into the shared image store of the server. Thus the websites of other
customers cannot see the image or use it.

Only the websites of the customer of the image can use the image. This rule applies to the
administrator too.

## Add an image

1. Open **Container images**.
2. Select **Add image**.
3. Type a name for the image.
4. Type the image reference with its registry and no tag, for example `ghcr.io/acme/shop`.
5. Type the tag.
6. Type the HTTP port of the container. The default is 8080.
7. Optional: type a start command. Leave it empty to use the command of the image.
8. For a private registry, select **The registry needs a sign-in**. Type the user name and a
   token that can only read packages.
9. Select **Add image**.

The panel connects to the registry before it adds the image. When the registry does not have
the tag, or refuses the sign-in, the panel shows the reason.

With the CLI:

```sh
CF_REGISTRY_PASSWORD=ghp_example cf container-images add "Shop API" \
  --image ghcr.io/acme/shop --tag 1.4 --port 3000 --user octocat
```

## Make a website from an image

1. Open **Websites**, then select **New website**.
2. Under **Runtime**, in **Own container images**, select the image.
3. Complete the form, then select **Create website**.

The image must answer HTTP on its port. It can write files only to `/app` (the files of the
website) and to `/tmp`.

## Update an image

The panel does not look for new versions of an image of a customer. When you push a new
version of the tag, update the image:

1. Open **Container images**.
2. In the row of the image, open the menu and select **Get the latest digest**.

The panel asks the registry for the digest of the tag again. When the digest is new, each
website of the image gets it. The agent starts the new version on a copy, does a health check,
and then switches. When the health check of a website fails, the website keeps the version
that it had: the old digest, the old port and the old start command. The **Runtime** tab of
the website then shows a warning.

A new port or a new start command also goes to each website of the image.

To try again for a website that has the old version, select **Get the latest digest** again.
The website gets the current version also when the tag has no new digest. A website that
moved to a different server during the update gets the current version in the same way.

With the CLI:

```sh
cf container-images update "Shop API"
```

## Change the image of a website

1. Open the website, then open the **Runtime** tab.
2. In **Container image**, select a different image of the customer.
3. Select **Change image**.

## Remove an image

You can remove an image only when no website uses it. Change the runtime of each website
first. The registry keeps the image.

When you change the runtime of a website, wait until the job of the change is complete. Then
remove the old image. While the job is open, the panel does not remove the old image: when the
job fails, the website goes back to that image.

## Security

- **Sign-in.** The panel keeps the password of a registry encrypted, and the API never gives
  it. The password is not in the job. The panel adds it each time that it sends a job to the
  agent. The agent writes it to `~/.cf-registry/auth.json` in the home directory of the
  website user, with mode `0600`, from its standard input. The agent removes the file after
  the pull, also when the pull fails. The state of the agent does not keep the sign-in.
- **Sign-in of the job.** The job has the ID of its image. The panel adds the sign-in of that
  image only, and only when the image is an image of the customer of the website and the job
  has the reference of the image. Thus a job that waited in the queue never sends the sign-in
  of a different image to a different registry.
- **Transfer.** The panel refuses the transfer of a website that runs an image of its
  customer. The image and its sign-in stay with the customer. Change the runtime of the
  website first.
- **Signature policy.** The signature policy of the server
  (`/etc/containers/policy.json`) refuses each image with no signature of the release key or
  of the key of a pack. An image of a customer has no such signature. Thus its pull uses a
  different policy file, `/etc/cloudfactory/container-images-policy.json`, that accepts an
  image with no signature. The installer writes this file, and root owns it. The pull is by
  digest, so the server gets the image that the panel pinned and no other.
- **Registry address.** The panel connects only to a public address of the registry. It finds
  the addresses one time, checks each one, and connects to an address that it checked. It
  follows no redirect. Thus a customer cannot make the panel connect to an address in the
  private network of the operator.
- **Sandbox.** The image runs in gVisor with the limits of the plan, as each other website.

## Known limits

- The agent resolves the name of the registry again when it pulls the image. The pull is by
  digest, so a different address can give only an image with the pinned digest.
- An image of a customer has no signature check and no vulnerability scan.
- The panel accepts a tag only. To pin a specific digest, push a tag for it.

Not tested on a real server: the pull with the policy of the images of the customers, and the
pull from a private registry.
