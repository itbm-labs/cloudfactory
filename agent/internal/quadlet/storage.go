package quadlet

import (
	"fmt"
	"strconv"
	"strings"
)

// The storage instances of a server with the role "storage" (docs/storage.md). Each storage
// instance is one SeaweedFS process of one customer: "weed server" with a master, a volume
// server, a filer and the S3 API in one process. Only the S3 API listens outside the network
// namespace of the container, and the container publishes only its port, on ServiceAddress.
// The firewall of the installer lets only root and the edge proxy connect to that address.

const (
	// StorageFirstPort and StoragePorts are the ports of the storage instances on
	// ServiceAddress: 18000 to 18999. The panel gives each storage instance of a server its own
	// port (App\Models\StorageInstance::FIRST_PORT and PORTS).
	StorageFirstPort = 18000
	StoragePorts     = 1000
	// StorageS3Port is the port of the S3 API in the container.
	StorageS3Port = 8333
	// StorageImageUser is the UID and the GID of the user "weed" in the SeaweedFS image.
	StorageImageUser = 999
	// StorageData is the data directory in the container: the volumes, the metadata of the
	// master and the filer store (leveldb).
	StorageData = "/data"
	// StorageConfigDir has the S3 identities (s3.json) in the container. The directory, not the
	// file, is a volume: the agent replaces the file in one step, and SeaweedFS then reads the
	// new file when it gets SIGHUP.
	StorageConfigDir = "/etc/cloudfactory-s3"
	// StorageVolumes is the largest number of volumes of a storage instance. Each bucket is a
	// collection of SeaweedFS with its own volumes. A volume grows only when it gets data, so
	// the number does not use disk space. With "-volume.max=0", SeaweedFS would compute the
	// number from the free space of the file system, and a user quota does not change that.
	StorageVolumes = 256
	// StorageStopSeconds is the time that SeaweedFS gets to write its data before it stops.
	StorageStopSeconds = 30
)

// StorageInstance is the input for the unit of a storage instance.
type StorageInstance struct {
	ID       string
	Customer string
	Image    string
	Gvisor   Runtime
	// DataDir is the data directory on the host. The Unix user of the storage instance owns it.
	DataDir string
	// ConfigDir holds s3.json on the host. Root owns it, and only the group of the user can
	// read it.
	ConfigDir string
	// Port is the port of the S3 API on ServiceAddress.
	Port      int
	Limits    Limits
	DiskBytes int64
}

// StorageContainer is the name of the container of a storage instance and of its unit, for
// example "cf-storage-01jbq3z5k8n6t4w2x9y7r5p3s1".
func StorageContainer(id string) string { return "cf-storage-" + id }

// CheckStoragePort checks the port of a storage instance on ServiceAddress.
func CheckStoragePort(port int) error {
	if port < StorageFirstPort || port >= StorageFirstPort+StoragePorts {
		return fmt.Errorf("the port of a storage instance must be %d to %d, not %d", StorageFirstPort, StorageFirstPort+StoragePorts-1, port)
	}
	return nil
}

// StorageVolumeMB gives the size limit of one volume in MB for a disk limit: 1/16 of the disk,
// and 64 MB to 1024 MB. A small volume size lets a small disk have more buckets. With no disk
// limit, the size is 1024 MB.
func StorageVolumeMB(diskBytes int64) int64 {
	if diskBytes <= 0 {
		return 1024
	}
	return min(max(diskBytes>>20/16, 64), 1024)
}

// StorageArgs gives the arguments of "weed" in the container. The image runs "weed", so the
// first argument is the command "server".
//
//   - The master, the volume server and the filer listen only on 127.0.0.1 in the container.
//     The S3 API listens on all addresses of the container, and the container publishes only
//     its port.
//   - The IAM API, the embedded IAM API on the S3 port, WebDAV, SFTP, the Iceberg and the
//     Lance endpoints and the telemetry of the master are off. The values are in the command, also when they are the defaults of this
//     version, so that a new version of SeaweedFS with different defaults does not open them.
//   - With "-s3.config", the S3 API refuses each request that has no key of s3.json.
//   - An upload to a bucket that does not exist does not make the bucket. The agent makes the
//     buckets of the panel (docs/storage.md#buckets).
//   - "-s3.allowedOrigins=" with no value: a bucket with no CORS configuration gives no access
//     to a browser on a different origin. The default of SeaweedFS is all origins ("*"). The
//     agent sets the CORS rule of each bucket with the origins from the panel.
func StorageArgs(s StorageInstance) []string {
	return []string{
		"server",
		"-dir=" + StorageData,
		"-ip=127.0.0.1",
		"-ip.bind=127.0.0.1",
		"-master.telemetry=false",
		"-master.volumeSizeLimitMB=" + strconv.FormatInt(StorageVolumeMB(s.DiskBytes), 10),
		"-volume.max=" + strconv.Itoa(StorageVolumes),
		"-volume.index=leveldb",
		"-filer",
		"-s3",
		"-s3.ip.bind=0.0.0.0",
		"-s3.port=" + strconv.Itoa(StorageS3Port),
		"-s3.config=" + StorageConfigDir + "/s3.json",
		"-s3.autoCreateBucket=false",
		"-s3.allowedOrigins=",
		"-s3.port.iceberg=0",
		"-s3.port.lance=0",
		"-s3.iam=false",
		"-iam=false",
		"-webdav=false",
		"-sftp=false",
	}
}

// StorageUnit gives the container unit of a storage instance. The Unix user of the storage
// instance runs it, in its own gVisor sandbox.
func StorageUnit(s StorageInstance) string {
	user := strconv.Itoa(StorageImageUser)
	lines := []string{
		"[Unit]",
		"Description=Cloudfactory storage instance " + s.ID,
		"",
		"[Container]",
		"ContainerName=" + StorageContainer(s.ID),
		"Image=" + s.Image,
		"Pull=never",
		"GlobalArgs=" + s.Gvisor.GlobalArgs(),
		// Only the S3 API, only on the private service address. The edge proxy connects to it.
		"PublishPort=" + ServiceAddress + ":" + strconv.Itoa(s.Port) + ":" + strconv.Itoa(StorageS3Port),
		"Label=io.cloudfactory.service=storage",
		"Label=io.cloudfactory.storage-instance=" + s.ID,
		"Label=io.cloudfactory.customer=" + s.Customer,
		"NoNewPrivileges=true",
		"DropCapability=all",
		// The process runs as the user "weed" of the image, which is the Unix user of the
		// storage instance on the host. Each file that it writes has that owner, and the user
		// quota of that user is the disk limit.
		"UserNS=keep-id:uid=" + user + ",gid=" + user,
		"User=" + user,
		"Group=" + user,
		"ReadOnly=true",
		"Tmpfs=/tmp",
		"Volume=" + s.DataDir + ":" + StorageData + ":Z",
		"Volume=" + s.ConfigDir + ":" + StorageConfigDir + ":ro",
		"Exec=" + strings.Join(StorageArgs(s), " "),
		"StopTimeout=" + strconv.Itoa(StorageStopSeconds),
		"",
		"[Service]",
		"Restart=always",
		"TimeoutStartSec=900",
	}
	// The limits are on the cgroup of the service, as for a database server.
	lines = append(lines, LimitProperties(s.Limits)...)
	lines = append(lines,
		"",
		"[Install]",
		"WantedBy=default.target",
		"",
	)
	return Header + strings.Join(lines, "\n")
}
