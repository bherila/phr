# Sinus Sentinel event feedback

What a person says about one of Sinus Sentinel's detections is one canonical document per
event, shared by all of the patient's devices. Each device derives its own classifier
examples from these documents and never uploads them as enrollments. The server decides
which of two devices' answers stands. `PhrSinusEventFeedbackService` is the only writer of
`phr_sinus_event_feedback`, and writes the event's `false_positive_at`,
`corrected_to_event_type` and `corrected_at` from the document in the same transaction.

Both endpoints take the session or a paired device's bearer token. Reading needs access to
the patient, writing needs manager access.

## The document

| Field | Value |
| --- | --- |
| `source_event_uuid` | The event's `client_event_uuid`. |
| `event_type` | The class the detector gave the event. Only in responses: a device never downloads other devices' events, so it learns the class here. |
| `state` | `none`, `confirmed`, `corrected` or `false_positive`. |
| `target_class` | The corrected class. Set exactly when `state` is `corrected`, and never the detected class. |
| `embedding`, `embedding_dim`, `model_version` | The event's embedding as base64 of little-endian f32, its length, and the model it came from. Nullable. |
| `peak_dbfs`, `mean_dbfs`, `noise_floor_dbfs` | Levels of the window the embedding came from, -120 to 20. Nullable. |
| `capture_device_id` | The device that recorded the event. Nullable. |
| `actor_device_id` | The device the person answered on: 1 to 64 printable ASCII characters. |
| `feedback_updated_at` | When they answered: UTC, exactly `YYYY-MM-DDTHH:MM:SS.ffffffZ`. |
| `server_revision` | Only in responses. Goes up by one whenever the stored document changes. |

`embedding_dim` is at most 4096. YAMNet's 1024 dimensions are 4096 bytes, about 5.5 KB of
base64, so a document is about 6 KB, a full batch of 100 about 600 KB, and a patient's first
download about 6 MB per thousand documents.

## `GET /api/phr/patients/{patient}/sinus-event-feedback`

Returns `{"sinus_event_feedback": [document, …], "can_manage": bool}`: every document,
embeddings included, because another device may need one to re-correct the event. The answer
has an `ETag` that changes when any document is added, changed or removed. Send it back in
`If-None-Match` to get a 304 instead of the documents.

## `PUT /api/phr/patients/{patient}/sinus-event-feedback/batch`

Takes `{"documents": [document, …]}`, 1 to 100 of them. Each is its own transaction and gets
its own result, in order. The answer is 200 whatever the results are; other statuses mean the
request itself was refused.

| `status` | `applied` | Meaning |
| --- | --- | --- |
| `applied` | true | The document is now the canonical one. |
| `stale` | false | The stored document stands. Also the answer to a document sent twice. |
| `conflict` | false | `code` is `event_missing`: the event has not been uploaded. Nothing was stored. Upload the event, then send the document again. |
| `rejected` | false | `code` is `clock_skew` (more than five minutes ahead of the server) or `invalid`. `reason` says why. |

`retryable` says whether sending the same document again later can succeed; it is true for
`event_missing` and `clock_skew`. `document` is the canonical document for `applied` and
`stale`, and null otherwise. A device adopts it either way.

## Which answer stands

The greater (`feedback_updated_at`, `actor_device_id`) wins, compared byte for byte. The
timestamp has a fixed width and is stored as text, so its byte order is its order in time and
is the same on MariaDB, PostgreSQL, SQLite and the devices. An equal pair is the same write
and changes nothing.

A document that wins without an embedding keeps the stored one, with its levels: they
describe the event, not one device's answer.

## Clients that only know flags

Released clients flag events through `respiratory-events/flag-batch`, which has no time and no
device. They keep working, and the two never disagree:

- An event with a document takes the flag through the document, stamped with the server's
  clock (or just after the stored time, if that is later) and the actor `legacy-flag`. A flag
  that says what the document already says changes nothing. A flag cannot express a
  confirmation, so clearing a flag that is not set leaves a `confirmed` document alone.
- An event without one is flagged as before. When its first document arrives and disagrees
  with a newer flag, the flag becomes the canonical document, keeping the embedding that
  arrived, and the arriving document is `stale`.

## Enrollments that name an event

Released clients also upload the examples they derived from feedback through
`sinus-enrollments/batch`, with a `source_event_uuid`. Those are still stored. A client that
sends `X-Sinus-Sentinel-Sync-Version: 2` or higher says it syncs feedback as documents, and
gets `rejected` for such a row, without failing the batch. A client that sends no header is
version 1. Once no version 1 client is in use, the endpoint can refuse these rows from
everyone.
