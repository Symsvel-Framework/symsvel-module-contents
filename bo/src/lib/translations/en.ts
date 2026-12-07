export default {
  "title": "Contents",
  "permissions": {
    "list": "Read contents and their revisions",
    "edit": "Create and edit contents",
    "publish": "Publish contents"
  },
  "errors": {
    "invalid_request": "Invalid data.",
    "unauthorized": "Session expired.",
    "forbidden": "Access denied.",
    "not_found": "Content not found.",
    "conflict": "Content has changed or a value already exists.",
    "unavailable": "Service unavailable."
  }
} as const;
