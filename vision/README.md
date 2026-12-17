# Vision

Servicio Python/FastAPI para AWS Rekognition y YOLO. La prueba de vida y la comparación 1:1 ocurren al ingreso. Durante el examen, YOLO analiza fotogramas que recibe del portal para detectar cuántas personas aparecen. El servicio procesa las imágenes en memoria.

Configura credenciales AWS para `rekognition:CreateFaceLivenessSession`, `rekognition:GetFaceLivenessSessionResults`, `rekognition:CompareFaces` y `sts:AssumeRole` sobre el rol en `AWS_LIVENESS_ROLE_ARN`. El rol temporal entregado al navegador debe tener únicamente `rekognition:StartFaceLivenessSession`. Usa una región compatible con Face Liveness.

Copia `.env.example` a `.env` y ejecuta `docker compose up --build` desde este directorio. En Railway usa el [Dockerfile](Dockerfile) con raíz del servicio `/vision`. La imagen incluye el peso preentrenado de YOLO y PyTorch para CPU.
