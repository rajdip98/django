"""
A Django file storage that keeps uploaded files in the database.

Free plans on Render, Railway, Fly.io and Koyeb (and every Vercel function)
start each deploy with a fresh disk, so files saved to MEDIA_ROOT disappear:
the UPI QR codes an admin uploaded would vanish. With MEDIA_STORAGE=database
(the default on those hosts when a database is set up) uploads go into the
portal_storedfile table instead and last as long as the database does.

The site reads uploads only through FieldFile.open(), so nothing else changes.
"""
import posixpath

from django.conf import settings
from django.core.files.base import ContentFile
from django.core.files.storage import Storage
from django.utils.deconstruct import deconstructible
from django.utils.encoding import filepath_to_uri


@deconstructible
class DatabaseStorage(Storage):
    def _model(self):
        from .models import StoredFile

        return StoredFile

    @staticmethod
    def _clean(name):
        return posixpath.normpath(str(name).replace("\\", "/")).lstrip("/")

    def _open(self, name, mode="rb"):
        if "w" in mode or "a" in mode or "+" in mode:
            raise ValueError("Files in the database are read-only; save a new file instead.")
        try:
            row = self._model().objects.get(name=self._clean(name))
        except self._model().DoesNotExist:
            raise FileNotFoundError(name) from None
        data = bytes(row.content)
        return ContentFile(data if "b" in mode else data.decode(), name=row.name)

    def _save(self, name, content):
        name = self._clean(name)
        if hasattr(content, "seek"):
            content.seek(0)
        data = b"".join(chunk if isinstance(chunk, bytes) else chunk.encode() for chunk in content.chunks())
        self._model().objects.create(name=name, content=data, size=len(data))
        return name

    def delete(self, name):
        if name:
            self._model().objects.filter(name=self._clean(name)).delete()

    def exists(self, name):
        return self._model().objects.filter(name=self._clean(name)).exists()

    def size(self, name):
        row = self._model().objects.filter(name=self._clean(name)).values_list("size", flat=True).first()
        if row is None:
            raise FileNotFoundError(name)
        return row

    def url(self, name):
        # Same address the file system storage would give. The site shows
        # uploads through its own views, so this is only used for labels.
        return settings.MEDIA_URL + filepath_to_uri(self._clean(name))

    def listdir(self, path):
        prefix = self._clean(path).rstrip("/")
        prefix = prefix + "/" if prefix not in ("", ".") else ""
        dirs, files = set(), []
        for name in self._model().objects.filter(name__startswith=prefix).values_list("name", flat=True):
            rest = name[len(prefix):]
            if "/" in rest:
                dirs.add(rest.split("/", 1)[0])
            else:
                files.append(rest)
        return sorted(dirs), files
