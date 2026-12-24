use rmcp::model::JsonObject;
use serde::de::DeserializeOwned;
use serde_json::Value;

use super::Refused;
use crate::models::FeedbackItem;

// What an agent passes to a tool. It reads what is wrong in the words of the validation rules.
pub struct Arguments(pub JsonObject);

impl Arguments {
    pub async fn report(&self) -> laravel::Result<FeedbackItem> {
        let id = number("id", self.required("id")?, i64::MAX)?;

        FeedbackItem::find(id)
            .await?
            .ok_or_else(|| Refused(format!("Report {id} was not found.")).into())
    }

    pub fn required(&self, name: &str) -> Result<&Value, Refused> {
        self.0
            .get(name)
            .filter(|value| match value {
                Value::Null => false,
                Value::String(text) => !text.trim().is_empty(),
                Value::Array(values) => !values.is_empty(),
                Value::Object(members) => !members.is_empty(),
                Value::Bool(_) | Value::Number(_) => true,
            })
            .ok_or_else(|| must(name, "is required"))
    }

    // From 1 up to `most`.
    pub fn number(&self, name: &str, default: i64, most: i64) -> Result<i64, Refused> {
        self.0
            .get(name)
            .map_or(Ok(default), |value| number(name, value, most))
    }

    pub fn choice<T: DeserializeOwned>(&self, name: &str) -> Result<Option<T>, Refused> {
        self.0
            .get(name)
            .filter(|value| *value != "")
            .map(|value| choice(name, value))
            .transpose()
    }

    pub fn text(&self, name: &str) -> Result<Option<&str>, Refused> {
        self.0
            .get(name)
            .filter(|value| !value.is_null())
            .map(|value| text(name, value))
            .transpose()
    }

    pub fn flag(&self, name: &str) -> Result<bool, Refused> {
        match self.0.get(name) {
            None => Ok(false),
            Some(Value::Bool(flag)) => Ok(*flag),
            Some(value) if *value == 1 || *value == "1" => Ok(true),
            Some(value) if *value == 0 || *value == "0" => Ok(false),
            Some(_) => Err(must(name, "must be true or false")),
        }
    }

    pub fn choices<T: DeserializeOwned>(&self, name: &str) -> Result<Vec<T>, Refused> {
        match self.0.get(name) {
            None => Ok(Vec::new()),
            Some(Value::Array(values)) => values
                .iter()
                .enumerate()
                .map(|(index, value)| choice(&format!("{name}.{index}"), value))
                .collect(),
            Some(_) => Err(must(name, "must be an array")),
        }
    }
}

pub fn text<'a>(name: &str, value: &'a Value) -> Result<&'a str, Refused> {
    value.as_str().ok_or_else(|| must(name, "must be a string"))
}

// The field is named as in the messages of the framework.
pub fn must(name: &str, rule: &str) -> Refused {
    Refused(format!("The {} field {rule}.", name.replace('_', " ")))
}

pub fn choice<T: DeserializeOwned>(name: &str, value: &Value) -> Result<T, Refused> {
    text(name, value)?;

    T::deserialize(value).map_err(|_| Refused(format!("The selected {name} is invalid.")))
}

fn number(name: &str, value: &Value, most: i64) -> Result<i64, Refused> {
    let number = match value {
        // 2.0 is a whole number as well.
        Value::Number(number) => number
            .as_i64()
            .or_else(|| number.as_f64()?.to_string().parse().ok()),
        Value::String(text) => text.trim().parse().ok(),
        _ => None,
    };

    match number.ok_or_else(|| must(name, "must be an integer"))? {
        ..1 => Err(must(name, "must be at least 1")),
        number if number > most => Err(must(name, &format!("must not be greater than {most}"))),
        number => Ok(number),
    }
}
