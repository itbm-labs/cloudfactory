package server

import (
	"context"

	"connectrpc.com/connect"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
)

// The jobs of the storage servers (docs/storage.md).

func (s *Service) DeleteStorageBucket(_ context.Context, r *connect.Request[agentv1.DeleteStorageBucketRequest]) (*connect.Response[agentv1.JobAccepted], error) {
	return s.submit(s.Deps.DeleteStorageBucket(r.Msg))
}

func (s *Service) DeleteStorageInstance(_ context.Context, r *connect.Request[agentv1.DeleteStorageInstanceRequest]) (*connect.Response[agentv1.JobAccepted], error) {
	return s.submit(s.Deps.DeleteStorageInstance(r.Msg))
}

func (s *Service) SetStorageBucket(_ context.Context, r *connect.Request[agentv1.SetStorageBucketRequest]) (*connect.Response[agentv1.JobAccepted], error) {
	return s.submit(s.Deps.SetStorageBucket(r.Msg))
}

func (s *Service) SetStorageInstance(_ context.Context, r *connect.Request[agentv1.SetStorageInstanceRequest]) (*connect.Response[agentv1.JobAccepted], error) {
	return s.submit(s.Deps.SetStorageInstance(r.Msg))
}

func (s *Service) SetStorageKeys(_ context.Context, r *connect.Request[agentv1.SetStorageKeysRequest]) (*connect.Response[agentv1.JobAccepted], error) {
	return s.submit(s.Deps.SetStorageKeys(r.Msg))
}

func (s *Service) SetStorageServer(_ context.Context, r *connect.Request[agentv1.SetStorageServerRequest]) (*connect.Response[agentv1.JobAccepted], error) {
	return s.submit(s.Deps.SetStorageServer(r.Msg))
}
