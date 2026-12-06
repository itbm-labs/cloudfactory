package panel

import (
	"context"
	"io"
)

// UploadDatabaseDump sends the file of a database export to the panel (docs/databases.md):
// PUT /api/agent/v1/database-dumps/{id}/file?offset=N, in pieces of ExportChunk bytes, as
// UploadExportPart does. It reads r to the end, and gives the number of bytes and their SHA-256
// hash.
func (c *Client) UploadDatabaseDump(ctx context.Context, dumpID string, r io.Reader) (int64, string, error) {
	return c.uploadPieces(ctx, "/api/agent/v1/database-dumps/"+dumpID+"/file", r)
}
