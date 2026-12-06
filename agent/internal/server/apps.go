package server

import (
	"context"

	"connectrpc.com/connect"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
)

// The install of an app from an app pack (docs/packs.md#the-app-contract-cf-app1).

func (s *Service) InstallApp(_ context.Context, r *connect.Request[agentv1.InstallAppRequest]) (*connect.Response[agentv1.JobAccepted], error) {
	return s.submit(s.Deps.InstallApp(r.Msg))
}
