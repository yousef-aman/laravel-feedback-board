use laravel::prelude::*;
use serde_json::{Value, json};
use sha1::{Digest, Sha1};

use crate::http::prepared_images;
use crate::models::FeedbackPreparedReply;
use crate::names::Names;

pub fn prepared_reply(reply: &FeedbackPreparedReply, names: &Names) -> laravel::Result<Value> {
    let approver = names.person(reply.approver());

    Ok(json!({
        "state": reply.state,
        "outcome": reply.outcome,
        "body": reply.body,
        "image_url": image_url(reply)?,
        "written_by": writer(reply, names),
        "approved_by": approver.and_then(|_| names.get(reply.approver())),
        "fingerprint": reply.fingerprint(),
    }))
}

pub fn writer(reply: &FeedbackPreparedReply, names: &Names) -> Value {
    json!({ "name": names.get(reply.writer()), "key": reply.agent_key_name })
}

// Another image has another address, so that a browser doesn't show the old one.
fn image_url(reply: &FeedbackPreparedReply) -> laravel::Result<Option<String>> {
    let Some(path) = &reply.image.path else {
        return Ok(None);
    };
    let hash = hex::encode(Sha1::digest(path));

    Ok(Some(route!(
        prepared_images::show,
        id = reply.id,
        v = &hash[..12],
    )?))
}
