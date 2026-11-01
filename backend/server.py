"""Forwards /api/* (routed to :8001 by the preview ingress) to the PHP app served by Apache on :3000."""
import httpx
from fastapi import FastAPI, Request
from starlette.background import BackgroundTask
from starlette.responses import StreamingResponse

UPSTREAM = "http://127.0.0.1:3000"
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
