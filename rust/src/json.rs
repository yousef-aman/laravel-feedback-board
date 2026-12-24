use serde::Serialize;
use serde_json::Serializer;
use serde_json::ser::PrettyFormatter;

pub fn pretty(document: &impl Serialize) -> laravel::Result<String> {
    let mut text = Vec::new();
    let indented = PrettyFormatter::with_indent(b"    ");
    document.serialize(&mut Serializer::with_formatter(&mut text, indented))?;

    Ok(String::from_utf8(text)?)
}
