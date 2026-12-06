package server

import (
	"context"
	"errors"

	"connectrpc.com/connect"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
	"github.com/itbm/cloudfactory/agent/internal/actions"
)

func (s *Service) SearchMailLogs(ctx context.Context, r *connect.Request[agentv1.SearchMailLogsRequest]) (*connect.Response[agentv1.MailLogSearchResult], error) {
	out, err := s.Deps.SearchMailLogs(ctx, r.Msg)
	if err != nil {
		return nil, mailLogError(err)
	}
	return connect.NewResponse(out), nil
}

// mailLogError gives the error of a search of the delivery log its code for the panel. The
// search reads the journal of the host, not the mail server, so a different error is not
// "unavailable".
func mailLogError(err error) error {
	var invalid *actions.InvalidError
	switch {
	case errors.As(err, &invalid):
		return connect.NewError(connect.CodeInvalidArgument, err)
	case errors.Is(err, actions.ErrNoMail):
		return connect.NewError(connect.CodeFailedPrecondition, err)
	case errors.Is(err, context.DeadlineExceeded):
		return connect.NewError(connect.CodeDeadlineExceeded, err)
	}
	return connect.NewError(connect.CodeInternal, err)
}
