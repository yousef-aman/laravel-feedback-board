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

    assert_eq!(references, 6);
    Ok(())
}
