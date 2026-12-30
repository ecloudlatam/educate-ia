FROM python:3.12-slim
ENV PYTHONDONTWRITEBYTECODE=1 PYTHONUNBUFFERED=1 PORT=8000 HOST=0.0.0.0
WORKDIR /app
RUN apt-get update && apt-get install -y --no-install-recommends git libgl1 libglib2.0-0 && rm -rf /var/lib/apt/lists/*
ARG SERVICE_ROOT=.
COPY ${SERVICE_ROOT}/requirements.txt .
RUN pip install --no-cache-dir torch torchvision --index-url https://download.pytorch.org/whl/cpu \
    && pip install --no-cache-dir -r requirements.txt \
    && pip install --no-cache-dir git+https://github.com/ultralytics/CLIP.git
COPY ${SERVICE_ROOT}/build_weights.py .
RUN python build_weights.py && rm -f build_weights.py
COPY ${SERVICE_ROOT}/main.py .
COPY ${SERVICE_ROOT}/monitoring ./monitoring
EXPOSE 8000
CMD ["sh", "-c", "exec uvicorn main:app --host \"$HOST\" --port \"$PORT\""]
