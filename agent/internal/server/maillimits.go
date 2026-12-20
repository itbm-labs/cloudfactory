package server

import (
	"context"

	"connectrpc.com/connect"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
)

func (s *Service) SetMailLimits(_ context.Context, r *connect.Request[agentv1.SetMailLimitsRequest]) (*connect.Response[agentv1.JobAccepted], error) {
	return s.submit(s.Deps.SetMailLimits(r.Msg))
}
