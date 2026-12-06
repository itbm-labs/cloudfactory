package server

import (
	"context"

	"connectrpc.com/connect"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
)

// ExportDatabase starts the job that sends a dump of one database to the panel
// (docs/databases.md).
func (s *Service) ExportDatabase(_ context.Context, r *connect.Request[agentv1.ExportDatabaseRequest]) (*connect.Response[agentv1.JobAccepted], error) {
	return s.submit(s.Deps.ExportDatabase(r.Msg))
}
