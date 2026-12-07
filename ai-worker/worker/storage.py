"""Read asset bytes from wherever ENV_MODE says they live."""
from __future__ import annotations

import os
from urllib.parse import urlparse

from .config import Settings


class StorageError(Exception):
    pass


class Storage:
    def __init__(self, s: Settings):
        self.s = s
        self._gcs = None

    def _client(self):
        if self._gcs is None:
            from google.cloud import storage  # lazy: not needed in local mode

            self._gcs = storage.Client(project=self.s.gcp_project or None)
        return self._gcs

    def read(self, uri: str, max_bytes: int) -> bytes:
        u = urlparse(uri)
        if u.scheme == "file":
            root = os.path.realpath(self.s.uploads_dir)
            path = os.path.realpath(u.path)
            # Defense in depth: never read outside the shared uploads volume.
            if not path.startswith(root + os.sep):
                raise StorageError("path escapes uploads directory")
            if not os.path.isfile(path):
                raise StorageError("file not found on shared volume")
            if os.path.getsize(path) > max_bytes:
                raise StorageError("file exceeds size limit")
            with open(path, "rb") as fh:
                return fh.read()
        if u.scheme == "gs":
            blob = self._client().bucket(u.netloc).get_blob(u.path.lstrip("/"))
            if blob is None:
                raise StorageError("object not found in bucket")
            if (blob.size or 0) > max_bytes:
                raise StorageError("object exceeds size limit")
            return blob.download_as_bytes()
        raise StorageError(f"unsupported storage scheme: {u.scheme}")
