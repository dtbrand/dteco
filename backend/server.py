"""Forwards /api/* (routed to :8001 by the preview ingress) to the PHP app served by Apache on :3000."""
import asyncio
import hmac
import json
import logging
import os
import re
from pathlib import Path

import httpx
from dotenv import load_dotenv
from fastapi import BackgroundTasks, FastAPI, Request
from starlette.background import BackgroundTask
from starlette.responses import JSONResponse, StreamingResponse

load_dotenv(Path(__file__).parent / ".env")
log = logging.getLogger("arniya.cron")

UPSTREAM = "http://127.0.0.1:3000"
PRICE_DROP_SCRIPT = "/app/scripts/price_drop_alerts.php"
HOP_BY_HOP = {
    b"connection", b"keep-alive", b"proxy-authenticate", b"proxy-authorization",
    b"te", b"trailers", b"transfer-encoding", b"upgrade",
}

app = FastAPI(docs_url=None, redoc_url=None, openapi_url=None)
client = httpx.AsyncClient(base_url=UPSTREAM, timeout=httpx.Timeout(300.0), follow_redirects=False)
client.headers.clear()


@app.on_event("shutdown")
async def shutdown_client():
    await client.aclose()


async def run_price_drop_job(run_id: str):
    proc = await asyncio.create_subprocess_exec(
        "php", PRICE_DROP_SCRIPT, run_id, stdout=asyncio.subprocess.PIPE, stderr=asyncio.subprocess.STDOUT
    )
    out, _ = await proc.communicate()
    log.info("price-drop run %s exit=%s %s", run_id, proc.returncode, out.decode(errors="replace").strip())


@app.post("/api/cron/price-drops")
async def cron_price_drops(request: Request, background: BackgroundTasks):
    # Cron endpoints must ack 2xx immediately; enqueue/background the actual work.
    secret = os.environ.get("WEBHOOK_CRON_SECRET", "")
    auth = request.headers.get("authorization", "")
    token = auth[7:] if auth.lower().startswith("bearer ") else ""
    if not secret or not token or not hmac.compare_digest(token, secret):
        return JSONResponse({"detail": "unauthorized"}, status_code=401)
    try:
        envelope = json.loads(await request.body() or b"{}")
    except ValueError:
        return JSONResponse({"detail": "invalid body"}, status_code=400)
    if not isinstance(envelope, dict):
        return JSONResponse({"detail": "invalid body"}, status_code=400)
    run_id = request.headers.get("x-webhook-id") or envelope.get("run_id") or ""
    run_id = re.sub(r"[^A-Za-z0-9_.:-]", "", str(run_id))[:100]
    if not run_id:
        return JSONResponse({"detail": "missing run id"}, status_code=400)
    background.add_task(run_price_drop_job, run_id)
    return JSONResponse({"accepted": True, "run_id": run_id}, status_code=202)


@app.api_route("/{path:path}", methods=["GET", "POST", "PUT", "PATCH", "DELETE", "OPTIONS", "HEAD"])
async def proxy(path: str, request: Request):
    headers = [(k, v) for k, v in request.headers.raw if k.lower() not in HOP_BY_HOP]
    upstream_req = client.build_request(
        request.method,
        httpx.URL(path="/" + path, query=request.url.query.encode()),
        headers=headers,
        content=await request.body(),
    )
    upstream = await client.send(upstream_req, stream=True)
    response = StreamingResponse(
        upstream.aiter_raw(), status_code=upstream.status_code, background=BackgroundTask(upstream.aclose)
    )
    response.raw_headers = [(k.lower(), v) for k, v in upstream.headers.raw if k.lower() not in HOP_BY_HOP]
    return response
