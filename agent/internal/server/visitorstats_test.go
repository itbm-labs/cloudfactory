package server

import (
	"errors"
	"testing"

	"connectrpc.com/connect"

	"github.com/itbm/cloudfactory/agent/internal/actions"
)

func TestTheVisitorStatsErrorsHaveTheirCodes(t *testing.T) {
	for err, want := range map[error]connect.Code{
		&actions.InvalidError{Err: errors.New("the range of days is not valid")}: connect.CodeInvalidArgument,
		errors.New("this agent has no visitor statistics"):                       connect.CodeUnavailable,
	} {
		if got := connect.CodeOf(visitorStatsError(err)); got != want {
			t.Errorf("%v: %v, want %v", err, got, want)
		}
	}
}
