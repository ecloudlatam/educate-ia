FROM python:3.12-slim
ENV PYTHONDONTWRITEBYTECODE=1 PYTHONUNBUFFERED=1 PORT=8000 HOST=0.0.0.0
WORKDIR /app
ARG SERVICE_ROOT=.
COPY ${SERVICE_ROOT}/requirements.txt .
RUN pip install --no-cache-dir -r requirements.txt
COPY ${SERVICE_ROOT}/main.py ${SERVICE_ROOT}/question_graph.py ${SERVICE_ROOT}/langgraph.json ./
EXPOSE 8000
CMD ["sh", "-c", "exec uvicorn main:app --host \"$HOST\" --port \"$PORT\""]
