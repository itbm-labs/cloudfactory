// SPDX-License-Identifier: AGPL-3.0-only
package main

import (
	"context"
	"time"

	"go.mongodb.org/mongo-driver/v2/bson"
	"go.mongodb.org/mongo-driver/v2/mongo"
	"go.mongodb.org/mongo-driver/v2/mongo/options"
)

// driverDialer opens sessions with the official Go driver of MongoDB. The administrator
// authenticates with SCRAM-SHA-256 against the database admin.
func driverDialer(password string) dialer {
	return func(ctx context.Context, port string, admin bool) (session, error) {
		opts := options.Client().
			ApplyURI("mongodb://127.0.0.1:" + port + "/?directConnection=true").
			SetAppName("cf-manage").
			SetConnectTimeout(5 * time.Second).
			SetServerSelectionTimeout(5 * time.Second)
		if admin {
			opts.SetAuth(options.Credential{AuthMechanism: "SCRAM-SHA-256", AuthSource: "admin", Username: superuser, Password: password})
		}
		client, err := mongo.Connect(opts)
		if err != nil {
			return nil, err
		}
		return driverSession{client}, nil
	}
}

type driverSession struct {
	client *mongo.Client
}

func (s driverSession) command(ctx context.Context, db string, cmd bson.D, out any) error {
	res := s.client.Database(db).RunCommand(ctx, cmd)
	if out == nil {
		return res.Err()
	}
	return res.Decode(out)
}

func (s driverSession) close() {
	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()
	_ = s.client.Disconnect(ctx)
}
