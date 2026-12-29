# Arquitectura hexagonal de principio a fin

Un docente intenta eliminar dos libros. **El libro 7 tiene un plan y se conserva. El libro 8 tiene cero planes y se elimina.** Este ejemplo didáctico asume que el docente ya está autorizado. Usa datos ficticios y una base temporal, sin modificar el portal.

## 1. ¿Dónde está cada pieza?

| Zona | Pieza del ejemplo | Qué hace |
|---|---|---|
| Entrada | Ruta de la API | Reconoce la operación y extrae el identificador de la URL. |
| Adaptador de entrada | `EliminarLibroController` | Valida el formato del identificador y traduce el resultado a HTTP. |
| Puerto de entrada | `EliminarLibroEntrada` | Declara la operación `ejecutar(int $id)` que la aplicación ofrece. |
| Aplicación | `EliminarLibro` | Coordina buscar, validar y borrar. Es el caso de uso. |
| Dominio | `Libro` | Decide si la cantidad de planes permite el borrado. |
| Puerto de salida | `Biblioteca` | Declara las operaciones que la aplicación necesita de un repositorio. |
| Adaptador de salida | `BibliotecaSql` o `BibliotecaEnMemoria` | Implementa esas operaciones con SQL o con un arreglo. |
| Infraestructura | PDO y SQLite o PostgreSQL | Ejecuta las consultas y almacena los registros. |
| Configuración | Bloque de montaje o proveedor de Laravel | Elige el adaptador y conecta los objetos antes de atender la petición. |

Los puertos son los límites de la aplicación. Los adaptadores están fuera. **No hay que atravesar todas las filas en orden.** La aplicación primero obtiene el libro por el puerto de salida y después llama al dominio para decidir.

## 2. Qué depende de qué

```mermaid
flowchart LR
    R[Ruta HTTP] --> C[Controlador]
    subgraph N[Interior]
        subgraph A[Aplicación]
            I[Puerto de entrada]
            U[EliminarLibro]
            O[Puerto de salida · Biblioteca]
        end
        subgraph D[Dominio]
            L[Libro]
        end
        U -. implementa .-> I
        U --> L
        U --> O
        O -->|devuelve| L
    end
    C --> I
    SQL[BibliotecaSql] -. implementa .-> O
    M[BibliotecaEnMemoria] -. implementa .-> O
    SQL --> PDO[Conexión PDO] --> DB[(Base de datos)]
    M --> AR[Arreglo PHP]
```

La flecha de implementación va del adaptador al contrato porque el adaptador declara qué interfaz cumple. En tiempo de ejecución, el caso de uso llama al objeto que recibió. Ese objeto ya sabe cómo consultar los datos.

## 3. Qué ocurre al pulsar Eliminar

```mermaid
sequenceDiagram
    participant UI as Ruta y controlador
    participant U as EliminarLibro
    participant R as BibliotecaSql
    participant DB as Base de datos
    participant L as Libro
    UI->>U: ejecutar(id)
    U->>R: buscar(id)
    R->>DB: Consultar libro y contar planes
    DB-->>R: Fila con id y cantidad
    R-->>U: Objeto Libro
    U->>L: validarBorrado()
    alt Libro 7 con un plan
        L-->>U: Error de dominio
        U-->>UI: HTTP 409 al traducir el error
    else Libro 8 sin planes
        L-->>U: Validación superada
        U->>R: borrar(8)
        R->>DB: Eliminar registro
        R-->>U: Operación completada
        U-->>UI: El controlador responde HTTP 204
    end
```

## 4. Ejemplo completo y ejecutable en PHP 8.2 o superior

Copia el bloque entero en un archivo PHP y ejecútalo con PDO SQLite habilitado. La ruta y la respuesta HTTP se simulan dentro del proceso. Las consultas SQL se ejecutan realmente en SQLite. Al final se repite el mismo recorrido con un arreglo.

Busca primero **MONTAJE** al final del bloque para ver quién crea cada objeto. Después sigue **RUTA**, **CONTROLADOR** y **APLICACIÓN**.

```php
<?php
declare(strict_types=1);

// DOMINIO. La decisión está aquí.
final readonly class Libro
{
    public function __construct(public int $id, public int $cantidadPlanes) {}

    public function validarBorrado(): void
    {
        if ($this->cantidadPlanes > 0) {
            throw new DomainException('El libro tiene planes vinculados.');
        }
    }
}

// PUERTO DE ENTRADA. Lo que puede solicitar el controlador.
interface EliminarLibroEntrada
{
    public function ejecutar(int $id): void;
}

// PUERTO DE SALIDA. Un contrato con dos métodos sin implementación.
interface Biblioteca
{
    public function buscar(int $id): Libro;
    public function borrar(int $id): void;
}

// APLICACIÓN. Este caso de uso coordina los pasos.
final class EliminarLibro implements EliminarLibroEntrada
{
    public function __construct(private Biblioteca $libros) {}

    public function ejecutar(int $id): void
    {
        $libro = $this->libros->buscar($id);
        $libro->validarBorrado(); // Si lanza una excepción, la ejecución termina aquí.
        $this->libros->borrar($libro->id);
    }
}

// CONTROLADOR. Adaptador de entrada HTTP.
final class EliminarLibroController
{
    public function __construct(private EliminarLibroEntrada $caso) {}

    public function __invoke(string $id): array
    {
        $numero = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($numero === false) {
            return [400, 'Identificador inválido'];
        }
        try {
            $this->caso->ejecutar($numero);
            return [204, null];
        } catch (DomainException $error) {
            return [409, $error->getMessage()];
        } catch (OutOfBoundsException $error) {
            return [404, 'Libro inexistente'];
        }
    }
}

// RUTA. Simula la selección del controlador que haría Laravel.
function atender(string $metodo, string $ruta, EliminarLibroController $controlador): array
{
    if ($metodo === 'DELETE' && preg_match('~^/libros/([^/]+)$~D', $ruta, $partes)) {
        return $controlador($partes[1]); // PHP llama a __invoke().
    }
    return [404, 'Ruta inexistente'];
}

// ADAPTADOR DE SALIDA SQL. Aquí llega la conexión al constructor.
final class BibliotecaSql implements Biblioteca
{
    public function __construct(private PDO $conexion) {}

    public function buscar(int $id): Libro
    {
        $consulta = $this->conexion->prepare(
            'SELECT l.id, COUNT(p.id) AS cantidad
             FROM libros l LEFT JOIN planes p ON p.libro_id = l.id
             WHERE l.id = ? GROUP BY l.id'
        );
        $consulta->execute([$id]);
        $fila = $consulta->fetch(PDO::FETCH_ASSOC);
        if (!$fila) {
            throw new OutOfBoundsException('Libro inexistente');
        }
        return new Libro((int) $fila['id'], (int) $fila['cantidad']);
    }

    public function borrar(int $id): void
    {
        $consulta = $this->conexion->prepare('DELETE FROM libros WHERE id = ?');
        $consulta->execute([$id]);
    }
}

// ADAPTADOR DE SALIDA PARA PRUEBAS. Los datos viven en un arreglo.
final class BibliotecaEnMemoria implements Biblioteca
{
    public function __construct(private array $datos) {}

    public function buscar(int $id): Libro
    {
        return $this->datos[$id] ?? throw new OutOfBoundsException('Libro inexistente');
    }

    public function borrar(int $id): void
    {
        unset($this->datos[$id]);
    }

    public function contiene(int $id): bool
    {
        return isset($this->datos[$id]);
    }
}

// INFRAESTRUCTURA. Datos de prueba en una base SQL temporal.
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('PRAGMA foreign_keys = ON');
$pdo->exec('CREATE TABLE libros (id INTEGER PRIMARY KEY)');
$pdo->exec('CREATE TABLE planes (
    id INTEGER PRIMARY KEY,
    libro_id INTEGER NOT NULL REFERENCES libros(id) ON DELETE RESTRICT
)');
$pdo->exec('INSERT INTO libros VALUES (7), (8)');
$pdo->exec('INSERT INTO planes VALUES (1, 7)');

// MONTAJE. El mismo caso de uso acepta ambos adaptadores.
$sql = new BibliotecaSql($pdo);
$memoria = new BibliotecaEnMemoria([
    7 => new Libro(id: 7, cantidadPlanes: 1),
    8 => new Libro(id: 8, cantidadPlanes: 0),
]);

foreach (['SQL' => $sql, 'Arreglo' => $memoria] as $nombre => $repositorio) {
    $caso = new EliminarLibro($repositorio);
    $controlador = new EliminarLibroController($caso);

    // PETICIONES. La primera llamada entra por la ruta.
    foreach ([['7', 409], ['8', 204], ['8', 404], ['abc', 400]] as [$id, $esperado]) {
        [$estado, $mensaje] = atender('DELETE', "/libros/$id", $controlador);
        if ($estado !== $esperado) {
            throw new RuntimeException("Se esperaba $esperado y se recibió $estado");
        }
        echo "$nombre | DELETE /libros/$id | $estado $mensaje", PHP_EOL;
    }
}

$restantes = $pdo->query('SELECT id FROM libros')->fetchAll(PDO::FETCH_COLUMN);
if ($restantes !== [7] || !$memoria->contiene(7) || $memoria->contiene(8)) {
    throw new RuntimeException('El estado final es incorrecto');
}
echo 'Ambos adaptadores conservaron el libro 7 y eliminaron el 8.', PHP_EOL;
```

## 5. Qué acabas de comprobar

| Petición | Resultado | Quién tomó la decisión |
|---|---|---|
| Eliminar 7 | 409, conserva el libro | Libro detecta un plan. El controlador traduce el error. |
| Eliminar 8 | 204, borrado correcto | Libro permite la operación y el repositorio borra. |
| Eliminar 8 otra vez | 404, ya no existe | El repositorio no encuentra el registro. |
| Eliminar abc | 400, identificador inválido | El controlador lo rechaza antes de consultar. |

**Dos formas de memoria.** El primer adaptador utiliza una base SQLite temporal con tablas, consultas y claves foráneas. El segundo solo usa un arreglo de PHP. En ambos, `buscar()` devuelve un objeto Libro. Ese objeto ya tiene el método `validarBorrado()` porque está definido en su clase. Implementar Biblioteca no hereda ninguna lógica.

## 6. Cómo se traduciría a Laravel y PostgreSQL

En un proyecto Laravel, el proveedor crea las dependencias, el enrutador selecciona el controlador y el framework convierte la respuesta a HTTP. Este fragmento ilustra las sustituciones al ejemplo anterior. Usa tablas simplificadas, no las tablas reales del portal.

```php
// En el método register() del proveedor de servicios
$this->app->bind(Biblioteca::class, fn () =>
    new BibliotecaSql(DB::connection('pgsql')->getPdo())
);
$this->app->bind(EliminarLibroEntrada::class, EliminarLibro::class);

// En rutas, dentro de un grupo autenticado y autorizado para el libro
Route::delete('/libros/{id}', function (string $id, EliminarLibroController $controlador) {
    [$estado, $mensaje] = DB::connection('pgsql')->transaction(
        fn () => $controlador($id)
    );
    return $estado === 204
        ? response()->noContent()
        : response()->json(['mensaje' => $mensaje], $estado);
});
```

En producción, además de autorizar el acceso, hay que impedir eliminaciones en cascada si la regla exige conservar los planes. Una clave foránea con `ON DELETE RESTRICT` protege frente a un plan creado entre la lectura y el borrado. El adaptador debe traducir ese conflicto de integridad.

## 7. ¿Faltan servicios, eventos, managers o clientes REST?

- **Servicio de dominio.** Encajaría si una regla involucrara varias entidades, por ejemplo transferir planes entre libros de programas distintos. La regla actual cabe en Libro.
- **Evento de dominio.** `LibroEliminado` tendría sentido para avisar a otros procesos después de confirmar el borrado. El intento bloqueado del libro 7 no lo genera.
- **Manager.** Su nombre no determina la capa. Un administrador de conexiones pertenece a infraestructura. Un coordinador de la operación puede ser el propio caso de uso.
- **Cliente REST.** Si una API externa gestionara los libros, un adaptador BibliotecaRest podría utilizar ese cliente para implementar buscar y borrar. El controlador recibe peticiones y el cliente las envía.

La arquitectura hexagonal no exige crear todas estas clases. La prueba práctica es poder sustituir SQL por un arreglo sin modificar el dominio ni el caso de uso.

## 8. Cómo seguir el recorrido real en Educate

En el portal, abre [PracticeController](portal/app/Http/Controllers/PracticeController.php) y sigue el método `enter`.

1. **Entrada**. El controlador valida los diez dígitos y el consentimiento. Llama a [EnterPractice](portal/app/Practice/Application/EnterPractice.php).
2. **Aplicación**. El caso de uso consulta el enlace, la suspensión y el grupo mediante [PracticeStore](portal/app/Practice/Application/PracticeStore.php). Después pide verificar la identidad.
3. **Salida**. [VerifyIdentity](portal/app/Practice/Application/VerifyIdentity.php) pide una identidad al contrato [IdentityLookup](portal/app/Practice/Application/IdentityLookup.php). [AppServiceProvider](portal/app/Providers/AppServiceProvider.php) registra [EcuadorIdentityLookup](portal/app/Practice/Infrastructure/EcuadorIdentityLookup.php) como implementación.
4. **Dominio**. [Identity](portal/app/Practice/Domain/Identity.php) comprueba que el número coincida y el nombre sea válido.
5. **Resultado**. Antes de registrar el intento se comprueba de nuevo el acceso. El controlador recibe `AttemptAccess` para iniciar la sesión o `EntryDenied` para mostrar el motivo. Si el proveedor está caído, la cédula queda sin verificar y no se crea un intento.

### Dónde interviene el circuito

El [circuit breaker](portal/app/Infrastructure/Http/CircuitBreaker.php) protege la salida HTTP. Cada proveedor tiene su propio estado. MinerU separa la API de las transferencias de archivos. En Gemini, un lote paralelo cuenta como una operación y durante la recuperación se envía una sola página de prueba.

Con los [valores iniciales](portal/config/circuits.php), cinco fallos consecutivos abren el circuito durante 60 segundos. Cuentan los problemas de conexión, los tiempos de espera y las respuestas 408, 429 y 5xx. El contador expira tras diez minutos sin actividad. Una vez vencida la espera, la próxima solicitud obtiene permiso para probar el servicio. Los registros de transición son `circuit.open`, `circuit.half_open` y `circuit.closed`.

El estado usa la caché de Laravel. Se puede elegir Redis con `CIRCUIT_CACHE_STORE=redis` si todos los procesos tienen acceso a la misma instancia y prefijo. Si el bloqueo de caché lanza una excepción de infraestructura, se registra `circuit.cache_unavailable` y se conserva el tiempo de espera del cliente HTTP. El circuito por sí mismo no encola peticiones.

Las [pruebas del circuito](portal/tests/Feature/CircuitBreakerTest.php) simulan el paso del tiempo, las respuestas externas y la llegada de una segunda petición durante la prueba de recuperación.

## 9. Documentos en Educate

El recorrido de un PDF distingue la preparación, la subida en segundo plano y las consultas de progreso. El TXT entra a la indexación directamente. El [proveedor del módulo](portal/app/Providers/DocumentServiceProvider.php) registra los adaptadores.

```mermaid
flowchart LR
    UI[Filament] --> U[UploadDocument]
    U --> F[DocumentFiles]
    U --> R[DocumentRecords]
    U --> Q[UploadQueue]
    Q --> J[Trabajo de subida]
    J --> P[ProcessUpload]
    P --> E[DocumentExtractor]
    UI --> C[RefreshDocument]
    T[Comando programado] --> C
    C --> E
    C --> I[BuildDocumentIndex]
    U -->|TXT| I
    UI -->|Reconstruir| I
    I --> A[PageAnalysis]
    I --> D[IndexPolicy]
    I --> S[IndexStore]
    HTTP[Controlador web] --> L[ReadDocument]
    L --> B[ReadingStore]
    L --> H[PageRenderer]
```

- [UploadDocument](portal/app/Documents/Application/UploadDocument.php) registra el archivo y elige la ruta de procesamiento. [ProcessUpload](portal/app/Documents/Application/ProcessUpload.php) comprueba que el trabajo corresponde al archivo pendiente.
- [RefreshDocument](portal/app/Documents/Application/RefreshDocument.php) comparte la política de finalización entre Filament y el comando. Si el proveedor sigue trabajando o la indexación agotó el tiempo disponible, conserva el trabajo para la siguiente consulta.
- [BuildDocumentIndex](portal/app/Documents/Application/BuildDocumentIndex.php) recupera análisis previos y pide los faltantes. [IndexPolicy](portal/app/Documents/Domain/IndexPolicy.php) determina la jerarquía y los fragmentos. [SqlIndexStore](portal/app/Documents/Infrastructure/SqlIndexStore.php) publica la revisión en una transacción.
- [ReadDocument](portal/app/Documents/Application/ReadDocument.php) busca dentro de los segmentos y conserva la página del archivo y el número impreso. El [adaptador de lectura](portal/app/Documents/Infrastructure/SqlReadingStore.php) comprueba el acceso al libro y a las imágenes.
- El borrado sigue en el [módulo compartido de biblioteca](portal/app/Library/Application/DeleteMaterial.php) para aplicar la misma protección a materiales vinculados a planes.

La [prueba unitaria del índice](portal/tests/Unit/DocumentIndexTest.php) muestra cómo sustituir el análisis y el almacenamiento sin arrancar Laravel.

## 10. Revisión de los 21 archivos de portal/app/Services

El criterio de prioridad es cuántas reglas cambian cuando se reemplaza una dependencia y qué impacto tiene un fallo. Los enlaces apuntan a los archivos revisados.

### Cuatro servicios migrados

Los cuatro nombres originales siguen disponibles en `app/Services`. Reciben las llamadas del portal y delegan en sus casos de uso. [AppServiceProvider](portal/app/Providers/AppServiceProvider.php) conecta cada puerto con su implementación.

| Entrada | Aplicación | Dominio | Adaptadores de salida |
|---|---|---|---|
| [QuestionGraph](portal/app/Services/QuestionGraph.php) | [GenerateQuestionnaire](portal/app/Questions/Application/GenerateQuestionnaire.php) | [QuestionPolicy](portal/app/Questions/Domain/QuestionPolicy.php) limita las cantidades y valida las preguntas virtuales | [LangGraph](portal/app/Questions/Infrastructure/LangGraphQuestions.php), [Gemini](portal/app/Questions/Infrastructure/GeminiQuestions.php) y [SQL](portal/app/Questions/Infrastructure/SqlQuestionStore.php) |
| [ProctoringTracker](portal/app/Services/ProctoringTracker.php) | [TrackIncidents](portal/app/Proctoring/Application/TrackIncidents.php) | [StrikePolicy](portal/app/Proctoring/Domain/StrikePolicy.php) determina la suspensión y conserva el primer motivo | [Registro SQL](portal/app/Proctoring/Infrastructure/SqlIncidentStore.php) y [caché](portal/app/Proctoring/Infrastructure/LaravelIncidentCache.php) |
| [StudentRosterImporter](portal/app/Services/StudentRosterImporter.php) | [ImportStudents](portal/app/Roster/Application/ImportStudents.php) | [StudentRoster](portal/app/Roster/Domain/StudentRoster.php) normaliza, conserva los ceros iniciales y agrupa por identificación | [XLSX](portal/app/Roster/Infrastructure/XlsxReader.php), [PDF con Gemini](portal/app/Roster/Infrastructure/GeminiPdfReader.php) y [SQL](portal/app/Roster/Infrastructure/SqlRosterStore.php) |
| [AccountInvitations](portal/app/Services/AccountInvitations.php) | [ManageInvitations](portal/app/Invitations/Application/ManageInvitations.php) | [AccountPolicy](portal/app/Invitations/Domain/AccountPolicy.php) comprueba activación y reenvíos recientes | [Eloquent y tokens](portal/app/Invitations/Infrastructure/EloquentAccountStore.php) y [Resend](portal/app/Invitations/Infrastructure/ResendInvitationSender.php) |

#### Ejemplo de sustitución del proveedor

El caso de uso de preguntas recibe un [QuestionGenerator](portal/app/Questions/Application/Ports/QuestionGenerator.php). Le entrega un [GenerationRequest](portal/app/Questions/Application/GenerationRequest.php) y espera un [GeneratedQuestions](portal/app/Questions/Application/GeneratedQuestions.php). Con el token interno configurado, Laravel selecciona LangGraph. Sin él, selecciona Gemini directamente. Si LangGraph falla, la aplicación evita repetir la generación automáticamente con otro proveedor.

El caso de uso verifica las preguntas y pide al [QuestionStore](portal/app/Questions/Application/Ports/QuestionStore.php) guardar el resultado. La transacción empieza después de la generación. Si falla la inserción del escenario, se revierte también el cuestionario.

En supervisión, el adaptador bloquea el intento, cuenta las infracciones y aplica la política antes de confirmar la transacción. Si falta el registro de caché, la suspensión sigue vigente en SQL. En nóminas, el resumen cuenta identificaciones únicas y una actualización parcial conserva los datos previos que no se enviaron. En invitaciones, la emisión del token ocurre bajo bloqueo y el correo se envía después de liberar el bloqueo.

Las [pruebas de dominio](portal/tests/Unit/ServicePoliciesTest.php) se ejecutan sin iniciar Laravel. Las [pruebas de adaptadores](portal/tests/Feature/ServiceAdaptersTest.php) cubren guardado, reenvíos con un remitente simulado y reversión de una operación incompleta.

### Ocho servicios y sus contratos

| Entrada compatible | Regla o caso de uso | Salida |
|---|---|---|
| Practices | [PrepareCall](portal/app/Practice/Application/PrepareCall.php) valida las preguntas abiertas mediante VirtualQuestions. | PracticeCatalogFactory crea un catálogo por usuario. LaravelPracticeCatalog limita las consultas por institución y grupo. |
| PracticeLink | [FindActiveLink](portal/app/Practice/Application/FindActiveLink.php) distingue el enlace ausente del vencido o revocado. | LinkStore busca por hash. La fachada convierte cada resultado a 404 o 410. |
| ModulePermissions | [ManageModules](portal/app/Access/Application/ManageModules.php) limita la selección al catálogo de módulos. | PermissionStore conserva los permisos directos ajenos a módulos mediante Spatie. |
| ApiUsageLogger | [RecordUsage](portal/app/Usage/Application/RecordUsage.php) normaliza tokens y usa Pricing para estimar costos. | UsageStore guarda consumos. |
| GeminiClient | Preguntas y padrones dependen de [JsonGenerator](portal/app/Generation/Application/Ports/JsonGenerator.php). | GeminiGenerator usa HTTP, el circuito compartido y UsageRecorder. |
| Questionnaire | [QuestionText](portal/app/Questions/Domain/QuestionText.php) valida cantidad, longitud y respuestas. | La fachada convierte errores a validaciones Laravel y conserva las llamadas históricas a DocumentIngestion. |
| QuestionnaireFormatter | [FormatQuestions](portal/app/Questions/Application/FormatQuestions.php) interpreta el contenido con QuestionParser. | QuestionImages resuelve las imágenes accesibles al usuario. |
| StudyPlanDocumentExporter | [ExportStudyDocument](portal/app/Study/Application/ExportStudyDocument.php) asocia imágenes al material y prepara sus secciones para PDF. | StudyImages consulta los archivos del material y DocumentRenderer produce PDF o DOCX. |

### Cómo seguir una confirmación de respuesta

1. [ExamController](portal/app/Http/Controllers/ExamController.php) verifica el acceso y valida la petición HTTP.
2. [RunExam](portal/app/Oral/Application/RunExam.php) pide un bloqueo mediante ExamStore y lee el estado actualizado del intento.
3. [ExamRules](portal/app/Oral/Domain/ExamRules.php) detecta si la confirmación corresponde a una pregunta ya cerrada. En ese caso se devuelve el estado actual.
4. [SqlExamStore](portal/app/Oral/Infrastructure/SqlExamStore.php) condiciona la actualización al intento, posición, conversación y plazo. Si hay conflicto, el controlador responde con 409.

La acción createExam de [Workspace](portal/app/Filament/Pages/Workspace.php) delega en ManageTeaching. ReportStore comparte la consulta de materiales entre PDF y Word. Los adaptadores de correo y PDF se registran junto con los demás contratos en [AppServiceProvider](portal/app/Providers/AppServiceProvider.php). La acción createInstitution delega la transacción de creación de institución en InstitutionAccounts. Filament gestiona la asignación de grupos. RehearsalController delega en RehearseExam, que comprueba el acceso antes de abrir la sesión de ensayo.

### Adaptadores y servicios que ya delegan

| Servicio | Función actual |
|---|---|
| [BookIndexer](portal/app/Services/BookIndexer.php) | Conserva la interfaz previa de indexación y consultas para consumidores existentes. |
| [DocumentIngestion](portal/app/Services/DocumentIngestion.php) | Compatibilidad con llamadas previas de extracción y subida directa. |
| [BookReader](portal/app/Services/BookReader.php) | Renderizado y saneamiento del contenido del lector. |
| [PageInterpreter](portal/app/Services/PageInterpreter.php) | Adaptador de Gemini para el contrato de análisis de páginas. |
| [OralSession](portal/app/Services/OralSession.php) | Traduce la apertura de sesión a la respuesta del portal. |
| [OralResults](portal/app/Services/OralResults.php) | Delega la sincronización al caso de uso. El dominio decide qué transcripción y sugerencia corresponden. |
| [StudyPlanService](portal/app/Services/StudyPlanService.php) | Conecta los modelos Laravel con la conversación y su agente. |
| [QuestionnaireDocxExporter](portal/app/Services/QuestionnaireDocxExporter.php) | Composición de archivos DOCX. |
| [TeachingExamples](portal/app/Services/TeachingExamples.php) | Catálogo de ejemplos y controles Filament. Conviene separarlos si se reutiliza el catálogo fuera del panel. |

### Consultas desde HTTP

El método bookImage de [TeacherController](portal/app/Http/Controllers/TeacherController.php) recibe el identificador y llama a [ReadBookImage](portal/app/Documents/Application/ReadBookImage.php). Este caso usa ReadingStore. [SqlReadingStore](portal/app/Documents/Infrastructure/SqlReadingStore.php) limita el acceso al material y lee la imagen. El controlador traduce la ausencia del archivo a HTTP 404 y configura la respuesta.

| Entrada | Aplicación |
|---|---|
| Informes y archivos descargables | ExportReports y ExportMaterials |
| Invitación individual | InviteStudent |
| Autorización de calificación y sincronización de transcripciones | ReviewTeaching |
| Acceso oral, identidad y presencia | AccessExam, CheckIdentity y ObservePresence |
| Portada de práctica y ensayo | ShowPractice y RehearseExam |
| Inicio de voz y deduplicación de infracciones | StartExamVoice y ReportInfraction |

TeachingRequest centraliza el acceso al área docente. Los métodos privados de los controladores se limitan a preparar la descarga, devolver JSON y traducir los motivos de rechazo a respuestas HTTP.

[HttpBoundaryTest](portal/tests/Unit/HttpBoundaryTest.php) busca referencias directas a puertos de salida, servicios y operaciones de persistencia en controladores y solicitudes. Es una comprobación estática complementaria a las pruebas de flujo.

### Límites del cambio

Filament recibe consultas acotadas de los casos de uso para paginar las tablas. Los adaptadores aplican búsquedas y filtros. El panel conserva las reglas declarativas de unicidad y las referencias a modelos Laravel. Las firmas que usan objetos de usuario y arreglos conservan los formatos del portal. Los circuitos se aplican a llamadas externas.

[HexagonalServicesTest](portal/tests/Unit/HexagonalServicesTest.php) muestra cómo sustituir almacenamiento y renderizado sin iniciar Laravel. Desde portal se ejecuta con `php vendor/bin/phpunit tests/Unit/HexagonalServicesTest.php`.
