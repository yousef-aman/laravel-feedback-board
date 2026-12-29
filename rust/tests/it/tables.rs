use laravel::db;

use crate::support::create;

// Only MySQL makes these indexes by itself. Elsewhere, a missing one is a full read for each report.
#[laravel::test(app = create)]
async fn every_reference_to_a_table_has_an_index() -> laravel::Result<()> {
    let connection = db::default_connection()?;
    let tables = connection.schema().tables().await?;
    let mut references = 0;

    for table in tables
        .iter()
        .filter(|table| table.name.starts_with("feedback_"))
    {
        let indexes = connection.schema().indexes(&table.name).await?;
        for key in connection.schema().foreign_keys(&table.name).await? {
            assert!(
                indexes
                    .iter()
                    .any(|index| index.columns.starts_with(&key.columns)),
                "{}: {:?}",
                table.name,
                key.columns
            );
            references += 1;
        }
    }

    assert_eq!(references, 11);
    Ok(())
}

#[laravel::test(app = create)]
async fn the_id_of_a_user_can_be_as_long_as_its_type() -> laravel::Result<()> {
    let connection = db::default_connection()?;
    let mut users = 0;

    for table in connection.schema().tables().await? {
        let columns = connection.schema().columns(&table.name).await?;
        for id in &columns {
            let kind = id.name.strip_suffix("_id").map(|who| format!("{who}_type"));
            let Some(kind) = columns
                .iter()
                .find(|column| Some(&column.name) == kind.as_ref())
            else {
                continue;
            };
            assert_eq!(id.type_name, kind.type_name, "{}: {}", table.name, id.name);
            users += 1;
        }
    }

    assert_eq!(users, 9);
    Ok(())
}
