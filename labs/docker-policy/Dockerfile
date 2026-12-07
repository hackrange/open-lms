# Docker API policy filter between the lab broker and docker-socket-proxy.
# Author: Tim Rice
FROM python:3.13-alpine@sha256:9ef1a599f863231c3d91e941389bfdc4a2d6070557243d54df1a4e57015b960e
COPY policy.py /app/policy.py
USER 65534:65534
EXPOSE 2375
CMD ["python3", "-I", "-u", "/app/policy.py"]
