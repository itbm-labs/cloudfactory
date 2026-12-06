package server

import (
	"context"
	"errors"

	"connectrpc.com/connect"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/actions"
)

// Visitor statistics (docs/visitor-statistics.md).

func (s *Service) SetVisitorStats(_ context.Context, r *connect.Request[agentv1.SetVisitorStatsRequest]) (*connect.Response[agentv1.JobAccepted], error) {
	return s.submit(s.Deps.SetVisitorStats(r.Msg))
}

func (s *Service) GetVisitorStats(ctx context.Context, r *connect.Request[agentv1.GetVisitorStatsRequest]) (*connect.Response[agentv1.VisitorStats], error) {
	out, err := s.Deps.GetVisitorStats(ctx, r.Msg)
	if err != nil {
		return nil, visitorStatsError(err)
	}
	return connect.NewResponse(out), nil
}

// visitorStatsError gives the error of a request for the visitor statistics its code for the
// panel.
func visitorStatsError(err error) error {
	var invalid *actions.InvalidError
	if errors.As(err, &invalid) {
		return connect.NewError(connect.CodeInvalidArgument, err)
	}
	return connect.NewError(connect.CodeUnavailable, err)
}
