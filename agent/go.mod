module github.com/itbm/cloudfactory/agent

go 1.26.0

toolchain go1.27.4

require (
	connectrpc.com/connect v1.21.1
	google.golang.org/protobuf v1.36.12
)

require golang.org/x/sys v0.51.0

// zstd for the backup archives of other panels (internal/migrate).
require github.com/klauspost/compress v1.21.0

// The country database of the visitor statistics (internal/visitorstats).
require github.com/oschwald/maxminddb-golang/v2 v2.10.0

tool (
	connectrpc.com/connect/cmd/protoc-gen-connect-go
	google.golang.org/protobuf/cmd/protoc-gen-go
)
