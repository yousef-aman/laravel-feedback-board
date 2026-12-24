package migrations

import "go.laravel.com/schema"

// userIDLength has room for a number, a UUID or a ULID as text.
const userIDLength = 64

func userRef(table *schema.Blueprint, name string) {
	table.String(name + "_type")
	table.String(name + "_id").Length(userIDLength)
}

func nullableUserRef(table *schema.Blueprint, name string) {
	table.String(name + "_type").Nullable()
	table.String(name + "_id").Length(userIDLength).Nullable()
}
