package server

import (
	"context"
	"errors"
	"fmt"
	"testing"

	"connectrpc.com/connect"

	"github.com/itbm/cloudfactory/agent/internal/actions"
)

func TestTheDeliveryLogErrorsHaveTheirCodes(t *testing.T) {
	for err, want := range map[error]connect.Code{
		&actions.InvalidError{Err: errors.New("the cursor is not valid")}: connect.CodeInvalidArgument,
		actions.ErrNoMail: connect.CodeFailedPrecondition,
		fmt.Errorf("journal: %w", context.DeadlineExceeded): connect.CodeDeadlineExceeded,
		errors.New("journalctl: exit status 1"):             connect.CodeInternal,
	} {
		if got := connect.CodeOf(mailLogError(err)); got != want {
			t.Errorf("%v: %v, want %v", err, got, want)
		}
	}
}
