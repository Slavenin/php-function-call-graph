FROM python:3.12-slim-bookworm

WORKDIR /app
ENV PYTHONDONTWRITEBYTECODE=1
RUN pip install --no-cache-dir --disable-pip-version-check networkx==3.7
COPY graph.py server.py ./

CMD ["python", "server.py"]
