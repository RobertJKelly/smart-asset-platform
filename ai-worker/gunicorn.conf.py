import os

bind = f"0.0.0.0:{os.environ.get('PORT', '8080')}"
workers = 1                # Cloud Run scales instances, not processes
threads = int(os.environ.get("GUNICORN_THREADS", "4"))
timeout = 300              # matches Cloud Run request timeout / Pub/Sub ack deadline
graceful_timeout = 20
accesslog = "-"
errorlog = "-"


def post_worker_init(worker):
    """In local mode, start the DB-polling consumer inside the worker process.
    In gcp mode Pub/Sub pushes work over HTTP, so no background thread runs
    (Cloud Run only guarantees CPU during requests)."""
    from worker.app import processor, pool, settings  # noqa: WPS433
    if settings.env_mode == "local":
        from worker import poller

        poller.start(processor, pool, settings.poll_interval, settings.processing_timeout_s)
