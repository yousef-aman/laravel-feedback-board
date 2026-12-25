package migrations

import "go.laravel.com/schema"

func userRef(table *schema.Blueprint, name string) {
	table.String(name + "_type")
	table.String(name + "_id")
}

func nullableUserRef(table *schema.Blueprint, name string) {
	table.String(name + "_type").Nullable()
	table.String(name + "_id").Nullable()
}
