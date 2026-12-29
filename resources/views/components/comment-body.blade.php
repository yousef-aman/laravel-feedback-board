@props(['comment'])
<x-feedback-board::text :text="(string) $comment->body" :format="$comment->bodyFormat()" :attachments="$comment->attachments" />
