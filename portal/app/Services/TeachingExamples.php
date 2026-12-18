<?php

namespace App\Services;

use Filament\Forms\Components\Select;
use Filament\Forms\Set;

class TeachingExamples
{
    private const GROUPS = [
        'Bachillerato Técnico y Comercio' => [
            'accounting',
            'entrepreneurship',
        ],
        'Bachillerato · Ciencias y Humanidades' => [
            'algebra',
            'physics',
            'chemistry',
            'biology',
            'history',
            'literature',
        ],
        'Educación Superior y Profesional' => [
            'api_design',
            'clinical_triage',
            'thesis_defense',
        ],
        'Educación Básica · Ejemplos rápidos' => [
            'water',
            'math',
            'service',
        ],
    ];

    private const EXAMPLES = [
        'accounting' => [
            'title' => 'Contabilidad · Partida doble, asientos y balance general',
            'syllabus' => 'Ecuación contable (Activo = Pasivo + Patrimonio), principio de partida doble, libro diario, IVA en compras y ventas, y estados financieros básicos.',
            'scenario' => 'Llevas la contabilidad de un negocio comercial. El propietario compró mercadería por 1 000 dólares más IVA pagando la mitad en efectivo y el resto a crédito a 30 días, y te pide explicar cómo se registra e impacta al balance.',
            'goal' => 'Aplicar correctamente la partida doble, clasificar cuentas de activo y pasivo, y explicar el efecto en el balance general.',
            'questions' => "¿Qué cuentas van en el Debe y cuáles en el Haber al registrar la compra de mercadería mitad al contado y mitad a crédito?\n¿Cómo se mantiene en equilibrio la ecuación contable (Activo = Pasivo + Patrimonio) después de esta operación?\n¿Cuál es la diferencia práctica entre un gasto operativo y la compra de inventario o activo fijo?\n¿Para qué sirve el balance general frente al estado de resultados al cierre del mes?",
            'expected' => "Debe: Inventario/Mercadería e IVA en compras; Haber: Caja/Bancos (parte pagada) y Cuentas por Pagar/Proveedores (crédito).\nAumenta el activo por mercadería e IVA, disminuye efectivo y aumenta el pasivo por el saldo pendiente, manteniendo la igualdad.\nEl gasto se consume en el periodo y reduce la utilidad; el inventario o activo fijo se capitaliza como recurso que genera beneficio futuro.\nEl balance muestra situación financiera a una fecha (activos, pasivos, patrimonio); el estado de resultados muestra ingresos, costos y utilidad de un periodo.",
            'rubric' => 'Evalúa precisión contable, dominio de partida doble, clasificación de cuentas y claridad técnica.',
            'criteria' => [
                'Identifica correctamente cuentas del Debe y del Haber incluyendo el manejo del IVA.',
                'Demuestra y justifica el equilibrio de la ecuación contable.',
                'Distingue con claridad entre activo, pasivo, patrimonio y gasto.',
                'Explica correctamente la utilidad del balance general y del estado de resultados.',
            ],
            'points' => [30, 25, 25, 20],
        ],
        'entrepreneurship' => [
            'title' => 'Emprendimiento y Gestión · Costos, margen y punto de equilibrio',
            'syllabus' => 'Costos fijos y variables, determinación del precio de venta, margen de contribución, punto de equilibrio y flujo de caja básico.',
            'scenario' => 'Un grupo de estudiantes emprende un taller de estampado de camisetas con costos fijos mensuales de 600 dólares, costo variable de 6 dólares por unidad y precio de venta de 12 dólares.',
            'goal' => 'Calcular el punto de equilibrio, diferenciar tipos de costos y proponer decisiones rentables para el emprendimiento.',
            'questions' => "¿Cuál es la diferencia entre costos fijos y costos variables en este emprendimiento? Da un ejemplo de cada uno.\n¿Cuántas camisetas deben vender al mes para alcanzar el punto de equilibrio y cómo lo calculaste?\nSi ofrecen un descuento del 20 % sin reducir costos, ¿cómo afecta al número de unidades necesarias para cubrir gastos?\n¿Por qué un emprendimiento puede tener buenas ventas pero quedarse sin dinero en caja?",
            'expected' => "Costos fijos no cambian con el volumen (arriendo, internet); variables dependen de cada unidad producida (camiseta en blanco, tinta).\nMargen de contribución = 12 - 6 = 6 dólares; punto de equilibrio = 600 / 6 = 100 camisetas al mes.\nEl precio baja a 9,60 y el margen cae a 3,60 dólares, por lo que necesitan vender 167 unidades para cubrir costos fijos.\nPor vender fiado/a crédito, comprar demasiado inventario al contado o gastar sin controlar fechas de cobro y pago.",
            'rubric' => 'Califica cálculo financiero correcto, comprensión de costos y criterio emprendedor.',
            'criteria' => [
                'Clasifica adecuadamente costos fijos y variables con ejemplos pertinentes.',
                'Calcula correctamente el margen de contribución y el punto de equilibrio (100 unidades).',
                'Analiza el impacto real de un descuento sobre la rentabilidad y el volumen necesario.',
                'Explica la importancia del flujo de caja para la sostenibilidad del negocio.',
            ],
            'points' => [20, 35, 25, 20],
        ],
        'algebra' => [
            'title' => 'Matemáticas · Funciones cuadráticas, sistemas y modelado',
            'syllabus' => 'Ecuaciones cuadráticas, discriminante, vértice de la parábola, sistemas de ecuaciones lineales y modelado de problemas reales.',
            'scenario' => 'En un proyecto de bachillerato modelan la ganancia mensual de una cafetería con una función cuadrática y deben explicar al docente cómo hallar el máximo y los puntos de equilibrio.',
            'goal' => 'Interpretar parámetros de una función cuadrática y resolver problemas aplicados justificando cada paso.',
            'questions' => "¿Qué indica el signo del discriminante (b² - 4ac) sobre las raíces reales de una ecuación cuadrática?\n¿Cómo encuentras el vértice de una parábola y qué representa en un problema de maximización de ganancias?\n¿Cuándo conviene resolver un sistema lineal por sustitución, eliminación o método gráfico?\nSi una función tiene dos raíces reales positivas, ¿qué significado práctico tienen en el modelo de ingresos y costos?",
            'expected' => "Positivo: dos raíces reales distintas; cero: una raíz real doble; negativo: sin raíces reales.\nVértice en x = -b/(2a) evaluado en f(x); representa el punto máximo (si a < 0) o mínimo (si a > 0).\nSustitución cuando una variable ya está despejada; eliminación cuando coeficientes se cancelan fácil; gráfico para visualizar intersección.\nSon los puntos de equilibrio donde la ganancia es cero; entre ambas raíces el proyecto genera utilidad positiva.",
            'rubric' => 'Evalúa dominio algebraico, interpretación geométrica y aplicación a situaciones reales.',
            'criteria' => [
                'Interpreta correctamente el discriminante y el número de soluciones reales.',
                'Calcula e interpreta el vértice como máximo o mínimo del modelo.',
                'Justifica la elección de métodos para resolver sistemas lineales.',
                'Conecta las raíces algebraicas con el significado práctico del problema.',
            ],
            'points' => [25, 30, 20, 25],
        ],
        'physics' => [
            'title' => 'Física · Leyes de Newton, fuerza y conservación de energía',
            'syllabus' => 'Inercia, segunda ley de Newton (F = m·a), acción y reacción, fricción, energía cinética y potencial gravitatoria.',
            'scenario' => 'Durante una práctica de laboratorio, un carrito desciende por una rampa inclinada y luego se frena sobre una superficie rugosa. Debes explicar el fenómeno usando las leyes de Newton y la energía.',
            'goal' => 'Relacionar fuerzas, aceleración y transformaciones energéticas con precisión conceptual.',
            'questions' => "¿Qué fuerzas actúan sobre el carrito mientras baja por la rampa y por qué acelera?\nSi duplicas la masa del carrito aplicando la misma fuerza neta, ¿qué ocurre con su aceleración según la segunda ley de Newton?\n¿Qué pasa con la energía potencial y cinética desde la cima de la rampa hasta que el carrito se detiene?\n¿Por qué se detiene el carrito al llegar a la superficie rugosa sin violar la ley de conservación de la energía?",
            'expected' => "Peso (componente paralela a la rampa), normal y fricción; acelera porque la componente del peso supera la fricción generando fuerza neta.\nLa aceleración se reduce a la mitad porque a = F/m es inversamente proporcional a la masa.\nAl bajar, la energía potencial gravitatoria se transforma en energía cinética; al frenar, la cinética disminuye hasta cero.\nLa fricción transforma la energía cinética en energía térmica (calor), conservando la energía total del sistema.",
            'rubric' => 'Evalúa rigor conceptual en mecánica clásica, uso correcto de magnitudes y explicación causal.',
            'criteria' => [
                'Identifica correctamente fuerzas actuantes y causa de la aceleración en la rampa.',
                'Aplica con exactitud la relación F = m·a ante cambios de masa.',
                'Describe correctamente la transformación entre energía potencial y cinética.',
                'Explica el papel de la fricción respetando la conservación de la energía.',
            ],
            'points' => [25, 25, 25, 25],
        ],
        'chemistry' => [
            'title' => 'Química · Enlaces químicos, reacciones y balanceo',
            'syllabus' => 'Enlace iónico y covalente, ley de conservación de la masa, balanceo de ecuaciones químicas, ácidos, bases y escala de pH.',
            'scenario' => 'En el laboratorio escolar comparan sal de mesa disuelta en agua frente a azúcar, y luego neutralizan un ácido débil con una base. Debes sustentar químicamente lo observado.',
            'goal' => 'Diferenciar enlaces químicos, justificar el balanceo de reacciones y explicar el comportamiento ácido-base.',
            'questions' => "¿En qué se diferencia un enlace iónico de un enlace covalente y por qué la sal disuelta conduce electricidad mientras el azúcar no?\n¿Por qué es obligatorio balancear una ecuación química antes de hacer cálculos estequiométricos?\nAl balancear una ecuación, ¿por qué se modifican los coeficientes y nunca los subíndices de las fórmulas?\n¿Qué ocurre con el pH cuando neutralizas un ácido con una base y qué productos suelen formarse?",
            'expected' => "En el iónico se transfieren electrones formando iones libres en agua que conducen corriente; en el covalente se comparten electrones sin formar iones.\nPor la ley de conservación de la masa (Lavoisier): debe haber igual número de átomos de cada elemento en reactivos y productos.\nCambiar subíndices altera la identidad química de la sustancia; los coeficientes solo ajustan proporciones moleculares.\nEl pH se acerca a 7 (neutro) y generalmente se forma una sal y agua.",
            'rubric' => 'Evalúa precisión química, fundamentos atómico-moleculares y explicación de fenómenos de laboratorio.',
            'criteria' => [
                'Distingue enlace iónico y covalente conectándolos con la conductividad eléctrica.',
                'Justifica el balanceo de ecuaciones mediante la ley de conservación de la masa.',
                'Explica correctamente la diferencia entre coeficientes y subíndices.',
                'Describe con precisión una reacción de neutralización y el cambio de pH.',
            ],
            'points' => [30, 25, 25, 20],
        ],
        'biology' => [
            'title' => 'Biología · Célula, ADN y división celular',
            'syllabus' => 'Estructura celular eucariota, función del ADN y ARN, mitosis y meiosis, y transmisión de características hereditarias.',
            'scenario' => 'Un comité académico evalúa tu dominio sobre biología celular y genética pidiéndote explicar cómo se conserva y transmite la información genética en los seres vivos.',
            'goal' => 'Explicar la función del ADN y diferenciar con rigor los procesos de mitosis y meiosis.',
            'questions' => "¿Qué papel cumple el ADN dentro de la célula y cómo interviene el ARN en la síntesis de proteínas?\n¿Cuál es la diferencia fundamental entre mitosis y meiosis en cuanto al número de cromosomas y su función biológica?\n¿Por qué la meiosis genera variabilidad genética mientras la mitosis produce células genéticamente idénticas?\n¿Qué consecuencia puede tener una mutación en una célula somática frente a una célula germinal?",
            'expected' => "El ADN almacena la información genética; el ARN mensajero copia esa información y la lleva a los ribosomas para sintetizar proteínas.\nLa mitosis produce 2 células diploides idénticas para crecimiento/reparación; la meiosis produce 4 células haploides (gametos) para reproducción sexual.\nPor el entrecruzamiento (crossing-over) y la distribución independiente de cromosomas homólogos.\nUna mutación somática afecta solo al individuo y no se hereda; una germinal puede transmitirse a la descendencia.",
            'rubric' => 'Valora exactitud biológica, terminología científica y claridad al contrastar procesos celulares.',
            'criteria' => [
                'Explica la relación funcional entre ADN, ARN y síntesis de proteínas.',
                'Contrasta con precisión mitosis y meiosis en función y carga cromosómica.',
                'Argumenta las fuentes de variabilidad genética en la meiosis.',
                'Distingue correctamente mutaciones somáticas y germinales.',
            ],
            'points' => [25, 30, 25, 20],
        ],
        'history' => [
            'title' => 'Historia y Ciudadanía · Independencia, Estado y Constitución',
            'syllabus' => 'Procesos independentistas de América Latina, división de poderes del Estado, democracia representativa y garantías constitucionales.',
            'scenario' => 'Participas en un coloquio de ciencias sociales sobre la evolución republicana y el funcionamiento del Estado democrático actual.',
            'goal' => 'Analizar causas históricas y sustentar la importancia de la separación de poderes y los derechos ciudadanos.',
            'questions' => "¿Qué factores internos y externos impulsaron los procesos de independencia en América Latina a inicios del siglo XIX?\n¿Por qué la división de poderes es esencial para evitar abusos en un Estado democrático?\n¿Cuál es la diferencia entre derechos civiles/políticos y derechos económicos/sociales?\n¿Qué mecanismos de participación ciudadana existen más allá del voto electoral?",
            'expected' => "Internos: desigualdad criollos-peninsulares, cargas fiscales y reformas borbónicas; externos: Ilustración, independencia de EE. UU., Revolución Francesa e invasión napoleónica.\nPermite frenos y contrapesos entre funciones del Estado, evitando la concentración absoluta de autoridad.\nCiviles/políticos protegen libertades y participación; económicos/sociales garantizan condiciones dignas como educación, salud y trabajo.\nRendición de cuentas, silla vacía, consulta popular, iniciativa legislativa ciudadana y veedurías.",
            'rubric' => 'Califica rigor histórico, comprensión cívica y capacidad de argumentación crítica.',
            'criteria' => [
                'Explica causas internas y externas relevantes de la independencia.',
                'Fundamenta el principio de separación de poderes y contrapesos.',
                'Diferencia adecuadamente categorías de derechos constitucionales.',
                'Identifica mecanismos concretos de participación ciudadana.',
            ],
            'points' => [25, 25, 25, 25],
        ],
        'literature' => [
            'title' => 'Lengua y Literatura · Ensayo argumentativo y lectura crítica',
            'syllabus' => 'Estructura del ensayo (tesis, argumentos, contraargumento y conclusión), falacias argumentativas, fuentes confiables y análisis crítico.',
            'scenario' => 'Defiendes oralmente un ensayo sobre el uso de inteligencia artificial en las aulas de bachillerato ante un jurado que evalúa tu capacidad argumentativa.',
            'goal' => 'Presentar una tesis clara, respaldarla con argumentos sólidos y refutar objeciones sin caer en falacias.',
            'questions' => "¿Cuál es tu tesis principal sobre el uso de herramientas de IA en educación y cómo la delimitas?\n¿Qué dos argumentos con evidencia o ejemplos concretos sostienen tu postura?\n¿Cuál es la objeción más fuerte en contra de tu tesis y cómo la refutas con rigor?\n¿Cómo evitarías caer en falacias como la generalización apresurada o el ataque personal durante un debate?",
            'expected' => "Tesis clara, debatible y acotada a un contexto educativo específico.\nArgumentos diferenciados respaldados por ejemplos observables, datos o criterio pedagógico.\nReconocimiento honesto de un contraargumento real (dependencia, plagio) respondido con criterios de mediación docente.\nVerificando fuentes, evitando generalizar por casos aislados y debatiendo ideas en lugar de atacar a la persona.",
            'rubric' => 'Evalúa claridad de tesis, solidez lógica, refutación de contraargumentos y expresión oral.',
            'criteria' => [
                'Formula una tesis precisa, coherente y claramente delimitada.',
                'Sustenta la postura con argumentos estructurados y evidencia pertinente.',
                'Integra y refuta un contraargumento con pensamiento crítico.',
                'Demuestra rigor lógico, vocabulario adecuado y fluidez oral.',
            ],
            'points' => [25, 30, 25, 20],
        ],
        'api_design' => [
            'title' => 'Programación · Diseño de API REST y seguridad',
            'syllabus' => 'Diseño de endpoints REST, códigos HTTP, autenticación basada en tokens, control de acceso por roles, idempotencia y manejo seguro de errores.',
            'scenario' => 'Eres el desarrollador backend responsable de diseñar la API de pagos de una plataforma web. El equipo técnico evalúa tus decisiones antes de pasar a producción.',
            'goal' => 'Justificar decisiones técnicas de diseño, seguridad e idempotencia ante escenarios reales de fallo.',
            'questions' => "¿Cómo estructurarías los endpoints y códigos HTTP para crear y consultar un cobro sin exponer datos internos?\n¿Qué mecanismo implementarías para evitar cobros duplicados si el cliente reintenta la misma petición?\n¿Cómo validarías permisos para impedir que un usuario consulte registros de otra organización?\n¿Qué registrarías en logs ante un error 500 y qué devolverías al cliente?",
            'expected' => "Verbos REST coherentes (POST/GET), 201/400/401/403/404 y respuestas sin trazas internas.\nUso de Idempotency-Key almacenada en BD/Redis con bloqueo atómico para devolver el mismo resultado.\nAutorización por institución/rol en servidor verificando pertenencia del recurso.\nLog estructurado con trace ID en servidor y mensaje genérico seguro al cliente.",
            'rubric' => 'Evalúa rigor técnico, criterio de seguridad y capacidad de justificar decisiones de ingeniería.',
            'criteria' => [
                'Define diseño REST coherente y manejo seguro de códigos HTTP y errores.',
                'Propone idempotencia y control de concurrencia para evitar duplicados.',
                'Aplica autorización estricta en servidor previniendo accesos indebidos.',
                'Explica observabilidad y comunicación clara de decisiones técnicas.',
            ],
            'points' => [25, 30, 30, 15],
        ],
        'clinical_triage' => [
            'title' => 'Salud · Entrevista clínica y signos de alarma',
            'syllabus' => 'Anamnesis dirigida, identificación de signos de alarma, priorización de atención y comunicación clara con el paciente.',
            'scenario' => 'Atiendes en valoración inicial a un adulto con dolor torácico intermitente y fatiga desde hace 48 horas. Debes conducir la entrevista sin omitir banderas rojas.',
            'goal' => 'Estructurar preguntas clínicas pertinentes, detectar signos de alarma y decidir la conducta inicial segura.',
            'questions' => "¿Qué preguntas prioritarias harías al inicio para caracterizar el síntoma principal?\n¿Qué signos de alarma te llevarían a derivar de inmediato a emergencias?\n¿Cómo explorarías antecedentes y medicación manteniendo claridad y calma?\n¿Qué indicaciones concretas y pautas de alarma darías al finalizar la valoración?",
            'expected' => "Inicio, localización, irradiación, intensidad, duración, factores desencadenantes y síntomas asociados.\nDisnea súbita, sudoración fría, síncope, irradiación a brazo/mandíbula, inestabilidad hemodinámica.\nPreguntas abiertas con lenguaje comprensible sobre enfermedades previas, fármacos y antecedentes.\nInstrucciones precisas, verificación de comprensión y señales claras para acudir a urgencias.",
            'rubric' => 'Evalúa seguridad del paciente, orden semiológico y calidad de comunicación clínica.',
            'criteria' => [
                'Realiza anamnesis estructurada y completa del síntoma principal.',
                'Identifica oportunamente banderas rojas y criterios de derivación urgente.',
                'Integra antecedentes relevantes manteniendo comunicación empática y clara.',
                'Formula pautas de seguimiento y alarma seguras y comprensibles.',
            ],
            'points' => [25, 35, 20, 20],
        ],
        'thesis_defense' => [
            'title' => 'Titulación y Posgrado · Defensa oral de proyecto o tesis',
            'syllabus' => 'Planteamiento del problema, marco teórico, metodología, validez de resultados y limitaciones del estudio.',
            'scenario' => 'Presentas la defensa oral de tu proyecto de titulación ante un tribunal evaluador que examinará la coherencia metodológica y el sustento de tus conclusiones.',
            'goal' => 'Defender la coherencia entre pregunta de investigación, método, evidencia y limitaciones.',
            'questions' => "¿Cuál es el problema concreto que aborda tu estudio y qué aporte genera?\n¿Por qué elegiste esa metodología y muestra frente a otras alternativas?\n¿Cómo respaldan tus resultados la conclusión principal sin sobregeneralizar?\n¿Cuál es la limitación más relevante del trabajo y cómo la mejorarías a futuro?",
            'expected' => "Formulación precisa del problema, objetivo verificable y contribución teórica o práctica.\nJustificación explícita de método, instrumentos, criterios de selección y control de sesgos.\nVinculación directa entre hallazgos, evidencia obtenida y alcance real de la muestra.\nReconocimiento crítico de restricciones y propuesta metodológica concreta.",
            'rubric' => 'Califica rigor académico, dominio metodológico, pensamiento crítico y solvencia oral.',
            'criteria' => [
                'Formula el problema y aporte de la investigación con claridad y rigor.',
                'Justifica el diseño metodológico y control de sesgos.',
                'Sostiene conclusiones coherentes con la evidencia obtenida.',
                'Reconoce limitaciones con criterio científico y propone mejoras futuras.',
            ],
            'points' => [20, 30, 30, 20],
        ],
        'water' => [
            'title' => 'Ciencias · El ciclo del agua',
            'syllabus' => 'Evaporación, condensación, precipitación y conservación del agua.',
            'scenario' => 'Tu clase observó que un charco desapareció al sol. Explica a un grupo de primaria qué ocurrió y cómo se forman las nubes.',
            'goal' => 'Relacionar los cambios de estado con fenómenos cotidianos.',
            'questions' => "¿Qué ocurrió con el agua del charco cuando salió el sol?\n¿Cómo se forman las gotas de una nube?\n¿Por qué puede volver a llover sobre el mismo lugar?",
            'expected' => "El agua se evaporó con el calor del sol.\nEl vapor se enfría y se condensa en gotas.\nEl agua vuelve en forma de precipitación.",
            'rubric' => 'Evalúa la explicación científica y su adecuación al público infantil.',
            'criteria' => ['Explica evaporación y condensación sin confundir los estados del agua.', 'Relaciona el charco, las nubes y la lluvia en una secuencia causal.', 'Usa palabras comprensibles y un ejemplo cotidiano.'],
            'points' => [45, 35, 20],
        ],
        'math' => [
            'title' => 'Matemáticas · Descuentos',
            'syllabus' => 'Porcentajes, precio final, descuentos sucesivos y estimación.',
            'scenario' => 'Atiendes una feria escolar. Una mochila cuesta 40 dólares y tiene un descuento del 25 %. Explica el cálculo a una familia.',
            'goal' => 'Calcular el ahorro y justificar la base de cada porcentaje.',
            'questions' => "¿Cuánto dinero ahorra la familia y cómo lo calculaste?\n¿Cuál es el precio final y cómo comprobarías tu respuesta?\nSi se aplica otro 10 % al precio rebajado, ¿cuánto paga la familia?",
            'expected' => "Ahorra 10 dólares.\nPaga 30 dólares.\nPaga 27 dólares.",
            'rubric' => 'Valora tanto los resultados como la explicación del procedimiento.',
            'criteria' => ['Calcula 10 dólares de ahorro y un precio de 30 dólares.', 'Aplica el segundo descuento sobre 30 dólares y obtiene 27.', 'Justifica las operaciones y expresa las cantidades en dólares.'],
            'points' => [40, 40, 20],
        ],
        'service' => [
            'title' => 'Atención al cliente · Pedido retrasado',
            'syllabus' => 'Escucha activa, verificación del pedido y acuerdos de seguimiento.',
            'scenario' => 'Trabajas en soporte. Una persona llama porque su pedido debía llegar ayer. Aún no hay una fecha de entrega confirmada.',
            'goal' => 'Atender el reclamo y acordar un seguimiento sin prometer una entrega incierta.',
            'questions' => "¿Cómo iniciarías la conversación con la persona afectada?\n¿Qué información mínima pedirías para localizar el pedido?\n¿Cómo cerrarías la llamada si todavía no tienes una fecha confirmada?",
            'expected' => "Escuchar y reconocer la molestia.\nPedir el número del pedido.\nAcordar plazo y canal para informar avances.",
            'rubric' => 'Califica las acciones concretas que propone la persona durante la llamada.',
            'criteria' => ['Reconoce la molestia y resume el problema con respeto.', 'Solicita el número de pedido y explica qué verificará.', 'Acuerda un plazo y un canal de seguimiento sin inventar fechas.'],
            'points' => [30, 30, 40],
        ],
    ];

    public static function selector(string $kind): Select
    {
        $groupedOptions = ['blank' => 'Crear desde cero'];
        foreach (self::GROUPS as $groupLabel => $keys) {
            $groupItems = [];
            foreach ($keys as $key) {
                if (isset(self::EXAMPLES[$key])) {
                    $groupItems[$key] = self::EXAMPLES[$key]['title'];
                }
            }
            $groupedOptions[$groupLabel] = $groupItems;
        }

        return Select::make('example')
            ->label('Elegir plantilla o ejemplo')
            ->options($groupedOptions)
            ->searchable()
            ->native(false)
            ->live()
            ->default('blank')
            ->selectablePlaceholder(false)
            ->dehydrated(false)
            ->helperText('Despliega el menú para elegir una plantilla por materia (Contabilidad, Física, Química, Biología, Historia, Programación, etc.) y autollenar los campos.')
            ->afterStateUpdated(function (Set $set, ?string $state) use ($kind) {
                foreach (self::fields($kind, $state) as $field => $value) {
                    $set($field, $value);
                }
            });
    }

    public static function fields(string $kind, ?string $id): array
    {
        $item = self::EXAMPLES[$id] ?? null;
        $title = $item['title'] ?? '';
        $criteria = [];
        foreach ($item['criteria'] ?? [] as $i => $criterion) {
            $criteria[] = ['description' => $criterion, 'points' => $item['points'][$i]];
        }
        $reference = [
            'expected' => $item['expected'] ?? '',
            'document' => $item['syllabus'] ?? '',
        ];
        if ($kind === 'exam') {
            return [
                ...$reference,
                'title' => $title,
                'syllabus' => $item['syllabus'] ?? '',
                'scenario_template' => null,
                'questions_template' => null,
                'rubric_template' => null,
                'scenario' => self::content(self::fields('scenario', $id)),
                'questions' => $item['questions'] ?? '',
                'rubric' => self::content(self::fields('rubric', $id)),
            ];
        }
        $data = ['title' => $title, 'body' => $item[$kind] ?? ''];
        if ($kind === 'questions') {
            $data += $reference;
        }
        if ($kind === 'scenario') {
            $data['goal'] = $item['goal'] ?? '';
        }
        if ($kind === 'rubric') {
            $data['criteria'] = $criteria;
        }

        return $data;
    }

    public static function content(array $data): string
    {
        $lines = [$data['body']];
        if (filled($data['goal'] ?? null)) {
            $lines[] = 'Objetivo · '.$data['goal'];
        }
        foreach ($data['criteria'] ?? [] as $row) {
            $lines[] = $row['points'].' puntos · '.$row['description'];
        }

        return implode("\n", $lines);
    }
}
