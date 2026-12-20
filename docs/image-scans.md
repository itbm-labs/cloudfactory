# Vulnerability scans of images

The servers scan the images of the websites for known vulnerabilities with
[Grype](https://github.com/anchore/grype). A scan finds the packages in an image, for example
the packages of Debian or Alpine Linux, npm packages and JAR files. Then it compares the
versions of the packages with a database of vulnerabilities.

The panel scans these images:

- The custom images that an administrator added (FR-307).
- The container images of the customers. Refer to [container-images.md](container-images.md).
- The images that a deploy builds from a Dockerfile. Refer to
  [container-images.md](container-images.md#builds-from-a-dockerfile).

The panel does not scan the official images or the images of the packs.

## See the results

- **Administrators.** Open **Images and updates**. The column **Vulnerabilities** of the table
  **Runtime images** shows the last scan of the current version of each custom image. Select
  **Details** to see the vulnerabilities.
- **Customers.** Open **Container images**. The column **Vulnerabilities** shows the last scan
  of the current version of each image.
- **Built images.** Open the **Deploys** tab of the website. The table **Releases** shows the
  scan of the image of each release that has a built image.

The details show the number of vulnerabilities of each severity, the vulnerabilities that have
a fixed version of the package, and the vulnerabilities that are known to be exploited. A
vulnerability is known to be exploited when it is in the
[catalogue of known exploited vulnerabilities](https://www.cisa.gov/known-exploited-vulnerabilities-catalog)
of CISA. The list has the 500 most severe vulnerabilities: the most severe first, then the
known exploited, and then the vulnerabilities with a fixed version.

To fix a vulnerability in a container image:

1. Update the base image or the package in the image.
2. Push the new version of the image to the registry.
3. On the page **Container images**, select **Get the latest digest**.

To fix a vulnerability in a built image:

1. Update the base image or the package in the Dockerfile.
2. Push the change to the branch.
3. Deploy the website again.

## When the panel scans an image

The panel scans each version of an image that a website runs. A version is a digest of an
image, or the image of one release.

- The command `cloudfactory:image-scans` runs each 10 minutes. It scans a version that has no
  scan, and it scans a version again 7 days after its last scan, because the database gets new
  vulnerabilities each day. A failed scan starts again after 1 day.
- When more websites run the same version, the panel scans it one time.
- A server does at most one scan at a time. The panel sends at most 3 scans to a server at a
  time. **Scan now** has the same limit.
- The panel does not scan the version of a website that is not running or stopped, of a
  website of a suspended customer, or of a website on a server that is offline or lost.
- **Scan now** on the page of an image scans the current version of the image at once. On the
  **Deploys** tab, **Scan now** scans the image of that release. Each release that has a built
  image keeps its image on the server, so you can also scan the image of a release that is not
  live. The API has these routes:
  - `POST /v1/images/{id}/scan` for a custom image (administrators only).
  - `POST /v1/container-images/{id}/scan` for a container image.
  - `POST /v1/websites/{websiteId}/deploy/releases/{releaseId}/scan` for a built image.
- The CLI has `cf images scan`, `cf images vulnerabilities`, `cf container-images scan` and
  `cf container-images vulnerabilities`.

A scan of a custom image or of a container image needs a website that runs the current
version, because the server scans the copy of the image that the website pulled. Thus a scan
needs no sign-in to a registry. An image that no website runs has no **Scan now**. A scan of a
built image uses the copy of the image of the release, in the storage of the website user.

## Turn the scans off

An administrator can turn the scans off:

1. Open **Images and updates**.
2. Clear **Scan the images for vulnerabilities**.

You can also use `PUT /v1/image-scans/settings` with `{"enabled": false}`. The panel then
starts no scans, and the pages show no **Scan now**. The results of the earlier scans stay.

## How a scan works

```text
 Panel ──► job ScanImage ──► worker
             1. root helper: vulnscan.prepare ──► user cf-vulnscan, database directory, unit
                cf-vulnscan: systemctl start cf-vulnscan-update.service ──► grype db update ──► grype.anchore.io
             2. website user: podman save ──► OCI archive in ~/.cf-vulnscan
                website user: systemd-run ──► podman run (gVisor, no network) ──► grype oci-archive:/scan/image.tar
```

1. The service user `cf-vulnscan` keeps the vulnerability database of the server in
   `/var/lib/cf-vulnscan/db`. Before a scan, the unit `cf-vulnscan-update.service` updates
   the database, at most one time in 12 hours. Anchore makes a new database each day. When
   the update fails and the server has a database, the scan uses that database. The next
   update is then after 1 hour.
2. The website user writes the image to an OCI archive in the directory `.cf-vulnscan` of its
   home directory. Podman and Grype also keep their temporary files in that directory. Before
   the archive, the agent makes sure that the disk of the home directory has free space of 3
   times the size of the image. If not, the scan fails. A user quota counts these files. A
   disk image does not limit the home directory.
3. The website user starts the image `vulnscan` in gVisor, with no network. Grype reads the
   archive and the database. The database is read-only.
4. The agent removes the archive when the scan ends.
5. The panel keeps the last result of each version in the table `image_scans`. A failed scan
   keeps the result of the scan before it. The panel removes the result of a version that no
   website runs 30 days after its last change. The result of a built image goes with its
   release.

The limits of a scan are 2 GiB of memory, one CPU and 30 minutes. They are the limits of the
scan, not of the website.

Only the administrators see the scans of the custom images. The users of a customer see the
scans of the images of the customer.

## Known limits

- A scan finds only known vulnerabilities in packages that Grype can find. A scan with no
  vulnerabilities does not prove that an image is safe. Grype does not find a vulnerability
  in your own code, or in a program that you copied into the image with no package data.
- A severity comes from the source of the vulnerability, for example the security tracker of
  the distribution or the GitHub advisory database. Some sources give no severity: the scan
  shows "unknown".
- The panel does not stop a deploy or an update because of a vulnerability. The panel sends no
  email about a scan, also when a scan fails.
- An image that no website runs has no scan.
- The scan of a custom image of an administrator runs on the website of a customer. The job of
  the scan is a job of that website, so its owner sees the job in the list of jobs. The job has
  no result.

Not tested on a real server: the update of the database by the unit `cf-vulnscan-update` as
the user `cf-vulnscan`, the scanner image in the shared image store, the archive of a real
image of a customer and of a built image with `podman save`, the check of the free disk space,
and the scan with `systemd-run` and its limits. A test scan in gVisor with the same arguments, as a different user and with a
read-only database, gave a correct result.
