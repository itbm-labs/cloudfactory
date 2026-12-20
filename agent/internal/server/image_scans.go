package server

import (
	"context"

	"connectrpc.com/connect"

	agentv1 "github.com/itbm/cloudfactory/agent/gen/cloudfactory/agent/v1"
)

// ScanImage starts the vulnerability scan of an image that a website runs
// (docs/image-scans.md). It runs Deps.ScanImageForVulnerabilities: Deps.ScanImage is the image
// of the malware scanner.
func (s *Service) ScanImage(_ context.Context, r *connect.Request[agentv1.ScanImageRequest]) (*connect.Response[agentv1.JobAccepted], error) {
	return s.submit(s.Deps.ScanImageForVulnerabilities(r.Msg))
}
