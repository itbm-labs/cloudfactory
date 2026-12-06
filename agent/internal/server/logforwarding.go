package server

import (
	"context"
	"errors"

	"connectrpc.com/connect"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/actions"
)

// Log forwarding (docs/log-forwarding.md).

func (s *Service) SetLogForwarding(_ context.Context, r *connect.Request[agentv1.SetLogForwardingRequest]) (*connect.Response[agentv1.JobAccepted], error) {
	return s.submit(s.Deps.SetLogForwarding(r.Msg))
}

func (s *Service) GetLogForwarding(ctx context.Context, r *connect.Request[agentv1.GetLogForwardingRequest]) (*connect.Response[agentv1.LogForwardingState], error) {
	out, err := s.Deps.GetLogForwarding(ctx, r.Msg)
	if err != nil {
		return nil, logForwardingError(err)
	}
	return connect.NewResponse(out), nil
}

func (s *Service) TestLogForwarder(ctx context.Context, r *connect.Request[agentv1.TestLogForwarderRequest]) (*connect.Response[agentv1.TestLogForwarderResult], error) {
	out, err := s.Deps.TestLogForwarder(ctx, r.Msg)
	if err != nil {
		return nil, logForwardingError(err)
	}
	return connect.NewResponse(out), nil
}

// logForwardingError gives the error of a request for the log forwarding its code for the panel.
func logForwardingError(err error) error {
	var invalid *actions.InvalidError
	if errors.As(err, &invalid) {
		return connect.NewError(connect.CodeInvalidArgument, err)
	}
	return connect.NewError(connect.CodeUnavailable, err)
}
