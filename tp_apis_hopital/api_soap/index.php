<?php
// api_soap/index.php
ini_set('soap.wsdl_cache_enabled', 0);

$dataFile = __DIR__ . "/consultations.json";
if (!file_exists($dataFile)) {
    file_put_contents($dataFile, json_encode(["consultations" => [], "next_id" => 1]));
}

// URLs des APIs REST (à adapter selon votre configuration)
define('API_PATIENTS', 'http://localhost/tp_apis_hopital/api_patients');
define('API_MEDECINS', 'http://localhost/tp_apis_hopital/api_medecins');

// ─── Fonctions Utilitaires ──────────────────────────────
function loadData($file) { 
    if (!file_exists($file)) return ["consultations" => [], "next_id" => 1];
    return json_decode(file_get_contents($file), true) ?? ["consultations" => [], "next_id" => 1]; 
}

function saveData($file, $data) { 
    return file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)); 
}

/**
 * Effectue une requête HTTP GET et décode le JSON de manière robuste
 */
function httpGet($url) {
    $ctx = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => 5,
            'ignore_errors' => true, // Permet d'intercepter la réponse même en cas d'erreur 404/500
            'header' => "Accept: application/json\r\n"
        ]
    ]);
    
    $response = @file_get_contents($url, false, $ctx);
    if ($response === false) return null;
    
    return json_decode($response, true);
}

// ─── Fonctions Métier SOAP ─────────────────────────────

/**
 * Crée une consultation en vérifiant les données via les API REST.
 */
function creer_consultation($args) {
    global $dataFile;

    // Déballage des paramètres si le client SOAP envoie un objet ou un tableau enveloppé
    if (is_object($args)) {
        $args = (array) $args;
    }

    // Extraction flexible (fonctionne en mode associatif OU en mode indexé)
    $patient_id = $args['patient_id'] ?? $args[0] ?? null;
    $medecin_id = $args['medecin_id'] ?? $args[1] ?? null;
    $motif      = $args['motif']      ?? $args[2] ?? null;
    $date       = $args['date']       ?? $args[3] ?? null;

    // Validation stricte de la présence des paramètres attendus
    if (empty($patient_id) || empty($medecin_id) || empty($motif) || empty($date)) {
        return [
            'return' => json_encode([
                "status" => "error", 
                "message" => "Paramètres manquants."
            ], JSON_UNESCAPED_UNICODE)
        ];
    }

    // 1. Vérifier le patient via l'API REST
    $urlPatient = API_PATIENTS . "/patients/" . (int)$patient_id;
    $rp = httpGet($urlPatient);
    
    if (!$rp) {
        return ['return' => json_encode(["status" => "error", "message" => "Impossible de joindre l'API Patients."], JSON_UNESCAPED_UNICODE)];
    }
    
    $patient = (isset($rp['status']) && $rp['status'] === 'success' && isset($rp['data'])) ? $rp['data'] : $rp;
    
    if (empty($patient) || !isset($patient['nom'])) {
        return ['return' => json_encode(["status" => "error", "message" => "Patient introuvable ou réponse non conforme."], JSON_UNESCAPED_UNICODE)];
    }

    // 2. Vérifier le médecin via l'API REST
    $urlMedecin = API_MEDECINS . "/medecins/" . (int)$medecin_id;
    $rm = httpGet($urlMedecin);
    
    if (!$rm) {
        return ['return' => json_encode(["status" => "error", "message" => "Impossible de joindre l'API Médecins."], JSON_UNESCAPED_UNICODE)];
    }
    
    $medecin = (isset($rm['status']) && $rm['status'] === 'success' && isset($rm['data'])) ? $rm['data'] : $rm;
    
    if (empty($medecin) || !isset($medecin['nom'])) {
        return ['return' => json_encode(["status" => "error", "message" => "Médecin introuvable ou réponse non conforme."], JSON_UNESCAPED_UNICODE)];
    }

    // Gestion propre de la disponibilité
    $estDisponible = isset($medecin['disponible']) && ($medecin['disponible'] === true || $medecin['disponible'] == 1 || $medecin['disponible'] === 'true');
    if (!$estDisponible) {
        return ['return' => json_encode(["status" => "error", "message" => "Le médecin n'est pas disponible."], JSON_UNESCAPED_UNICODE)];
    }

    // 3. Traitement et stockage de la consultation
    $db = loadData($dataFile);
    
    if (!is_writable(dirname($dataFile)) && !is_writable($dataFile)) {
        return ['return' => json_encode(["status" => "error", "message" => "Permissions d'écriture insuffisantes sur le stockage."], JSON_UNESCAPED_UNICODE)];
    }

    $consult = [
        "id"          => (int)$db['next_id'],
        "patient_id"  => (int)$patient_id,
        "medecin_id"  => (int)$medecin_id,
        "patient_nom" => trim(($patient['prenom'] ?? '') . " " . ($patient['nom'] ?? '')),
        "medecin_nom" => "Dr. " . trim(($medecin['prenom'] ?? '') . " " . ($medecin['nom'] ?? '')),
        "motif"       => $motif,
        "date"        => $date,
        "statut"      => "planifiée",
    ];
    
    $db['consultations'][] = $consult;
    $db['next_id']++;
    saveData($dataFile, $db);

    return [
        'return' => json_encode([
            "status" => "success", 
            "consultation" => $consult
        ], JSON_UNESCAPED_UNICODE)
    ];
}

/**
 * Liste toutes les consultations enregistrées.
 */
function lister_consultations() {
    global $dataFile;
    $db = loadData($dataFile);
    
    return [
        'return' => json_encode([
            "status" => "success",
            "data" => $db['consultations'],
            "total" => count($db['consultations'])
        ], JSON_UNESCAPED_UNICODE)
    ];
}

/**
 * Récupère une seule consultation par son ID.
 */
function get_consultation($consultation_id) {
    global $dataFile;
    
    if (is_object($consultation_id)) {
        $consultation_id = ((array) $consultation_id)['consultation_id'] ?? current((array)$consultation_id);
    }

    $db = loadData($dataFile);
    foreach ($db['consultations'] as $c) {
        if ($c['id'] === (int)$consultation_id) {
            return [
                'return' => json_encode(["status" => "success", "data" => $c], JSON_UNESCAPED_UNICODE)
            ];
        }
    }
    
    return [
        'return' => json_encode(["status" => "error", "message" => "Consultation introuvable"], JSON_UNESCAPED_UNICODE)
    ];
}

/**
 * Modifie le statut d'une consultation (planifiée, terminée, annulée).
 */
function changer_statut($args) {
    global $dataFile;
    
    if (is_object($args)) {
        $args = (array) $args;
    }
    
    $consultation_id = $args['consultation_id'] ?? $args[0] ?? null;
    $nouveau_statut  = $args['nouveau_statut']  ?? $args[1] ?? null;

    $valides = ["planifiée", "terminée", "annulée"];
    if (!in_array($nouveau_statut, $valides)) {
        return [
            'return' => json_encode([
                "status" => "error", 
                "message" => "Statut invalide. Valeurs autorisées : " . implode(', ', $valides)
            ], JSON_UNESCAPED_UNICODE)
        ];
    }
    
    $db = loadData($dataFile);
    foreach ($db['consultations'] as &$c) {
        if ($c['id'] === (int)$consultation_id) {
            $c['statut'] = $nouveau_statut;
            saveData($dataFile, $db);
            return [
                'return' => json_encode(["status" => "success", "message" => "Statut mis à jour", "data" => $c], JSON_UNESCAPED_UNICODE)
            ];
        }
    }
    
    return [
        'return' => json_encode(["status" => "error", "message" => "Consultation introuvable"], JSON_UNESCAPED_UNICODE)
    ];
}

/**
 * Récupère les consultations d'un patient spécifique.
 */
function consultations_par_patient($patient_id) {
    global $dataFile;
    
    if (is_object($patient_id)) {
        $patient_id = ((array) $patient_id)['patient_id'] ?? current((array)$patient_id);
    }

    $db = loadData($dataFile);
    $result = array_values(array_filter($db['consultations'], fn($c) => $c['patient_id'] === (int)$patient_id));
    
    return [
        'return' => json_encode([
            "status" => "success", 
            "data" => $result, 
            "total" => count($result)
        ], JSON_UNESCAPED_UNICODE)
    ];
}

// ─── Initialisation du Serveur SOAP ─────────────────────
$wsdl = __DIR__ . "/consultations.wsdl";

if (!file_exists($wsdl)) {
    die(json_encode([
        "status" => "error", 
        "message" => "Le fichier consultations.wsdl est introuvable dans le dossier."
    ], JSON_UNESCAPED_UNICODE));
}

$server = new SoapServer($wsdl);
$server->addFunction('creer_consultation');
$server->addFunction('lister_consultations');
$server->addFunction('get_consultation');
$server->addFunction('changer_statut');
$server->addFunction('consultations_par_patient');
$server->handle();