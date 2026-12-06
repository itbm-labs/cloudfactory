package validate

import (
	"fmt"
	"slices"
)

// PostgresExtension checks the name of a PostgreSQL extension: one of the set
// "postgresExtensions" of schema/input-rules.json. The name is then safe in SQL between double
// quotes.
func PostgresExtension(s string) error {
	if !slices.Contains(postgresExtensions, s) {
		return fmt.Errorf("validate: %q is not a PostgreSQL extension that a user can turn on", s)
	}
	return nil
}

// PostgresExtensions gives the set "postgresExtensions" of schema/input-rules.json, in
// alphabetical order.
func PostgresExtensions() []string { return slices.Clone(postgresExtensions) }
