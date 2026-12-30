# Visión

## Arquitectura

- `main.py` conecta los adaptadores con Monitoring. Las rutas autentican el token interno y traducen errores a HTTP. Conserva los contratos de sesión, verificación y presencia.
- `monitoring/application.py` coordina los puertos Identity y Detector. `monitoring/domain.py` contiene los umbrales, clases, reglas de presencia y decisión de prueba de vida.
- `monitoring/aws.py` integra STS y Rekognition. `monitoring/yolo.py` valida imágenes JPEG, selecciona pesos y serializa la inferencia. Si cambias el orden de clases verifica también `build_weights.py`.
- Mantén el límite de tamaño antes de decodificar y el límite de dimensiones antes de convertir la imagen. Evita almacenar fotos o registrar credenciales temporales.

## Entorno local

Desde `vision/`, crea un entorno aislado. Configura las variables de desarrollo de `.env.example` antes de iniciar la API.

```sh
python3.12 -m venv .venv
.venv/bin/python -m pip install -r requirements.txt -r requirements-test.txt
.venv/bin/python -m uvicorn main:app --host 127.0.0.1 --port 8001
```

## Pruebas

```sh
.venv/bin/python -m unittest discover -s tests -p 'test_monitoring.py'
.venv/bin/python -m unittest discover -s tests
```

## Estilo y seguridad

Usa nombres descriptivos en snake_case, cuatro espacios de sangría y tipos explícitos para contratos y resultados públicos. Añade una prueba de regresión cuando cambies una regla.

Las pruebas usan dobles y no requieren AWS ni pesos reales. Para probar la inferencia completa, usa la imagen Docker que prepara los pesos. Verifica el límite de bytes, los formatos inválidos, las detecciones repetidas y los umbrales de identidad. Al añadir paquetes locales, actualiza las instrucciones COPY del Dockerfile.
