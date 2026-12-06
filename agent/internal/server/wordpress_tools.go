package server

import (
	"context"

	"connectrpc.com/connect"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
)

// ConfigureWordPress starts the job that changes a WordPress site with WP-CLI commands from
// the panel (docs/wordpress.md).
func (s *Service) ConfigureWordPress(_ context.Context, r *connect.Request[agentv1.ConfigureWordPressRequest]) (*connect.Response[agentv1.JobAccepted], error) {
	return s.submit(s.Deps.ConfigureWordPress(r.Msg))
}
