package quadlet

import (
	"strings"
	"testing"
)

func storageInstance() StorageInstance {
	return StorageInstance{
		ID: "01jbq3z5k8n6t4w2x9y7r5p3s1", Customer: "01jbq3z5k8n6t4w2x9y7r5p3c1", Image: "ghcr.io/itbm-labs/seaweedfs:0.2.0",
		Gvisor:  Runtime{RunscPath: "/usr/local/bin/runsc", Platform: "systrap"},
		DataDir: "/var/lib/cf-db/storage/01jbq3z5k8n6t4w2x9y7r5p3s1/disk/data", ConfigDir: "/var/lib/cf-db/storage/01jbq3z5k8n6t4w2x9y7r5p3s1/config",
		Port: 18000, Limits: Limits{VCPUs: 1, MemoryBytes: 512 << 20}, DiskBytes: 10 << 30,
	}
}

// A storage instance publishes only the S3 API, only on the service address. It runs as the
// user of the image, with no capabilities, in gVisor, and the limits are on its cgroup.
func TestStorageUnit(t *testing.T) {
	u := StorageUnit(storageInstance())
	for _, want := range []string{
		"ContainerName=cf-storage-01jbq3z5k8n6t4w2x9y7r5p3s1\n",
		"Pull=never\n",
		"--runtime-flag=ignore-cgroups",
		"PublishPort=169.254.77.1:18000:8333\n",
		"Label=io.cloudfactory.storage-instance=01jbq3z5k8n6t4w2x9y7r5p3s1\n",
		"Label=io.cloudfactory.customer=01jbq3z5k8n6t4w2x9y7r5p3c1\n",
		"NoNewPrivileges=true\n",
		"DropCapability=all\n",
		"UserNS=keep-id:uid=999,gid=999\n",
		"User=999\n",
		"Group=999\n",
		"ReadOnly=true\n",
		"Volume=/var/lib/cf-db/storage/01jbq3z5k8n6t4w2x9y7r5p3s1/disk/data:/data:Z\n",
		"Volume=/var/lib/cf-db/storage/01jbq3z5k8n6t4w2x9y7r5p3s1/config:/etc/cloudfactory-s3:ro\n",
		"StopTimeout=30\n",
		"[Service]\nRestart=always\nTimeoutStartSec=900\nCPUQuota=100%\nMemoryMax=536870912\nMemorySwapMax=0\n",
		"WantedBy=default.target\n",
	} {
		if !strings.Contains(u, want) {
			t.Errorf("the unit has no %q:\n%s", want, u)
		}
	}
	if strings.Count(u, "PublishPort=") != 1 {
		t.Errorf("the unit publishes more than one port:\n%s", u)
	}
	for _, bad := range []string{"AddCapability", "PodmanArgs", "Network=host", "PidsLimit", "--memory", "--cpus"} {
		if strings.Contains(u, bad) {
			t.Errorf("the unit has %q:\n%s", bad, u)
		}
	}
}

// Only the S3 API listens on all the addresses of the container. The other APIs of SeaweedFS
// are off, or listen only on 127.0.0.1.
func TestStorageArgs(t *testing.T) {
	args := StorageArgs(storageInstance())
	if args[0] != "server" {
		t.Errorf("the first argument is %q, not the command", args[0])
	}
	have := map[string]bool{}
	for _, a := range args {
		have[a] = true
	}
	for _, want := range []string{
		"-ip=127.0.0.1", "-ip.bind=127.0.0.1", "-s3.ip.bind=0.0.0.0", "-s3.port=8333",
		"-s3.config=/etc/cloudfactory-s3/s3.json", "-s3.autoCreateBucket=false", "-s3.allowedOrigins=", "-s3.iam=false", "-iam=false", "-webdav=false", "-sftp=false",
		"-s3.port.iceberg=0", "-s3.port.lance=0", "-master.telemetry=false", "-volume.max=256",
		"-master.volumeSizeLimitMB=640", "-dir=/data",
	} {
		if !have[want] {
			t.Errorf("the arguments have no %q: %q", want, args)
		}
	}
	for _, a := range args {
		if strings.Contains(a, "0.0.0.0") && a != "-s3.ip.bind=0.0.0.0" {
			t.Errorf("%q listens on all addresses", a)
		}
		// With no value, a bucket with no CORS configuration allows no origin. The default of
		// SeaweedFS allows all origins.
		if strings.HasPrefix(a, "-s3.allowedOrigins") && a != "-s3.allowedOrigins=" {
			t.Errorf("%q allows origins for each bucket", a)
		}
	}
}

func TestStorageVolumeSize(t *testing.T) {
	for disk, want := range map[int64]int64{
		0:        1024,
		1 << 30:  64,
		10 << 30: 640,
		16 << 30: 1024,
		1 << 40:  1024,
	} {
		if got := StorageVolumeMB(disk); got != want {
			t.Errorf("StorageVolumeMB(%d) = %d, not %d", disk, got, want)
		}
	}
}

func TestStoragePorts(t *testing.T) {
	for _, port := range []int{18000, 18999} {
		if err := CheckStoragePort(port); err != nil {
			t.Errorf("%d: %v", port, err)
		}
	}
	for _, port := range []int{0, 22, 8333, 17999, 19000, 19432, 20000} {
		if CheckStoragePort(port) == nil {
			t.Errorf("the port %d is a port of a storage instance", port)
		}
	}
	// The ports of the storage instances are not the ports of the websites or of the services
	// of the agent on the service address.
	if StorageFirstPort+StoragePorts > 19000 {
		t.Errorf("the ports of the storage instances go to %d", StorageFirstPort+StoragePorts-1)
	}
}
