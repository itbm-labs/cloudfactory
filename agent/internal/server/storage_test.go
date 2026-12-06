package server

import (
	"context"

	"github.com/itbm/cloudfactory/agent/internal/caddy"
)

func (nopEdge) ApplyStorage(context.Context, string, string, string, []caddy.StorageBucket) error {
	return nil
}
