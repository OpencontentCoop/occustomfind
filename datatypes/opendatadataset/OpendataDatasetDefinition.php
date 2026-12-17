<?php

use Opencontent\Opendata\Api\Exception\ForbiddenException;

class OpendataDatasetDefinition implements JsonSerializable
{
    private static $role;

    private $properties = [];
    /**
     * @var string
     */
    private $itemName = 'Item';
    /**
     * @var array
     */
    private $fields = [];
    /**
     * @var string[]
     */
    private $views = [];
    /**
     * @var bool
     */
    private $apiEnabled = false;
    /**
     * @var array
     */
    private $facetsSettings = [];

    /**
     * @var bool
     */
    private $isEnabledSearchInput = false;

    /**
     * @var ?string
     */
    private $openingView;

    /**
     * @var array
     */
    private $calendarSettings = [];
    /**
     * @var array
     */
    private $tableSettings = [];
    /**
     * @var array
     */
    private $chartSettings;
    /**
     * @var array
     */
    private $counterSettings = [];
    /**
     * @var OpendataDatasetStorageInterface
     */
    private $storage;
    /**
     * @var bool
     */
    private $canEdit;
    /**
     * @var bool
     */
    private $canRead;
    /**
     * @var bool
     */
    private $canTruncate;
    private $extraUsers;


    public function __construct(array $properties = null)
    {
        if (!empty($properties)) {
            $this->properties = $properties;
            foreach ($properties as $property => $value) {
                if (property_exists($this, $property)) {
                    $this->$property = $value;
                }
            }
            $this->normalizeFields();
            $this->removeStaleFieldReferences();
        }
    }

    public static function getReadRole()
    {
        return self::initRole('Dataset read', [[
            'ModuleName' => 'customcalendar',
            'FunctionName' => 'calendar',
        ], [
            'ModuleName' => 'customdatatable',
            'FunctionName' => 'datatable',
        ], [
            'ModuleName' => 'customexport',
            'FunctionName' => 'export',
        ], [
            'ModuleName' => 'customfind',
            'FunctionName' => 'find',
        ], [
            'ModuleName' => 'customcounter',
            'FunctionName' => 'count',
        ], [
            'ModuleName' => 'forms',
            'FunctionName' => 'use',
        ]]);
    }

    public function grantPermissions($userLists, $datasetNodeId)
    {
        $datasetNodeId = (int)$datasetNodeId;
        if ($datasetNodeId > 0) {
            $db = eZDB::instance();
            $db->begin();
            $this->revokePermissions($datasetNodeId);
            $userLists = array_column($userLists, 'id');
            foreach ($userLists as $id) {
                self::getRole()->assignToUser($id, 'subtree', $datasetNodeId);
            }
            $db->commit();
        }
    }

    private function revokePermissions($datasetNodeId)
    {
        $role = self::getRole();
        $db = eZDB::instance();
        $node = eZContentObjectTreeNode::fetch($datasetNodeId, false, false);
        $limitIdent = 'Subtree';
        $limitValue = $node['path_string'];
        $query = "DELETE FROM ezuser_role WHERE role_id='$role->ID' AND limit_identifier='$limitIdent' AND limit_value='$limitValue'";
        $db->query($query);
    }

    /**
     * @return eZRole
     */
    public static function getRole()
    {
        if (self::$role === null) {
            self::$role = self::initRole('Dataset edit', [[
                'ModuleName' => 'opendatadataset',
                'FunctionName' => 'edit',
            ], [
                'ModuleName' => 'forms',
                'FunctionName' => 'use',
            ]]);
        }

        return self::$role;
    }

    private static function initRole($name, $policies, $reset = false)
    {
        $role = eZRole::fetchByName($name);
        if ($role instanceof eZRole && $reset) {
            $role->removeThis();
            $role = false;
        }
        if (!$role instanceof eZRole) {
            $role = eZRole::create($name);
            $role->store();

            foreach ($policies as $policy) {
                $role->appendPolicy($policy['ModuleName'], $policy['FunctionName'], isset($policy['Limitation']) ? $policy['Limitation'] : array());
            }
        }
        eZCache::clearByID(array('user_info_cache'));
        return $role;
    }

    /**
     * Crea una riga nuova. Con un campo di tipo identifier la chiave e' quel campo (stesso valore = stessa riga,
     * upsert voluto). Senza, la chiave deriva dal contenuto: una riga identica a una esistente NON la sovrascrive,
     * prende il primo guid libero (hash, hash_2, hash_3...). La scelta e' serializzata da un lock per dataset
     * per non assegnare lo stesso guid a due richieste parallele.
     */
    public function createDataset(OpendataDataset $dataset)
    {
        if (!$this->canEdit()) {
            throw new ForbiddenException($this->getItemName(), 'edit');
        }

        if ($this->hasIdentifierField()) {
            $dataset->setGuid($this->generateDatasetGuid($dataset));

            return $this->storeNewDataset($dataset);
        }

        $db = eZDB::instance();
        $prefix = $this->guidPrefix($dataset->getContext());
        $hash = OpendataDatasetGuid::hashOf($dataset->getData());
        $db->begin();
        try {
            $db->query("SELECT pg_advisory_xact_lock(hashtext('" . $db->escapeString($prefix) . "'))");
            $existingGuids = (new OpendataDatasetDBStorage())->listGuids($dataset->getContext(), $prefix . $hash);
            $dataset->setGuid(OpendataDatasetGuid::nextFree($prefix, $hash, $existingGuids));
            $result = $this->storeNewDataset($dataset);
            $db->commit();
        } catch (Throwable $e) {
            $db->rollback();
            throw $e;
        }

        return $result;
    }

    private function storeNewDataset(OpendataDataset $dataset)
    {
        $now = time();
        $dataset->setCreatedAt($now);
        $dataset->setModifiedAt($now);
        $dataset->setCreator(eZUser::currentUserID());

        if ($dataset->getContext() instanceof eZContentObjectAttribute){
            $dataset->getContext()->setAttribute('data_int', $dataset->getModifiedAt());
            $dataset->getContext()->store();
        }

        return $this->getStorage()->createDataset($dataset);
    }

    public function hasIdentifierField()
    {
        foreach ($this->getFields() as $field) {
            if ($field['type'] == 'identifier') {
                return true;
            }
        }

        return false;
    }

    /**
     * Prefisso comune dei guid di un dataset: "{contentclassattribute_id}_{contentobject_id}_".
     */
    public function guidPrefix($context)
    {
        return $context->attribute('contentclassattribute_id') . '_' . $context->attribute('contentobject_id') . '_';
    }

    /**
     * Guid delle righe gia' salvate. Come isEmpty() bypassa volutamente lo storage chain: la sorgente di verita' e' il DB.
     *
     * @return string[]
     */
    public function existingGuids($context)
    {
        return (new OpendataDatasetDBStorage())->listGuids($context);
    }

    /**
     * Guid "naturale" di una riga: per i dataset con campo identifier e' la chiave della riga, per gli altri e' il guid
     * della PRIMA riga con quei valori (le successive identiche lo ricevono da createDataset).
     */
    public function generateDatasetGuid(OpendataDataset $dataset, $occurrence = null)
    {
        $fieldName = null;
        foreach ($dataset->getDefinition()->getFields() as $field) {
            if ($field['type'] == 'identifier') {
                $fieldName = $field['identifier'];
            }
        }
        if ($fieldName) {
            $key = md5($dataset->getData($fieldName));
        } else {
            $key = md5(json_encode($dataset->getData()));
            if ($occurrence !== null) {
                $key .= '_' . $occurrence;
            }
        }

        return $this->guidPrefix($dataset->getContext()) . $key;
    }

    /**
     * @return bool
     */
    public function canEdit()
    {
        return $this->canEdit;
    }

    /**
     * @return string
     */
    public function getItemName()
    {
        return $this->itemName;
    }

    /**
     * @return array
     */
    public function getFields()
    {
        return $this->fields;
    }

    /**
     * @return OpendataDatasetStorageInterface
     */
    private function getStorage()
    {
        if ($this->storage === null || !$this->storage instanceof OpendataDatasetStorageInterface) {
            $this->storage = new OpendataDatasetChainStorage([
                new OpendataDatasetDBStorage(),
                new OpendataDatasetSolrStorage(),
            ]);
        }

        return $this->storage;
    }

    public function updateDataset(OpendataDataset $dataset)
    {
        if (!$this->canEdit()) {
            throw new ForbiddenException($this->getItemName(), 'edit');
        }

        if (!$this->canTruncate() && $dataset->getCreator() != eZUser::currentUserID()) {
            throw new ForbiddenException($this->getItemName(), 'edit');
        }

        $now = time();
        $dataset->setModifiedAt($now);

        return $this->getStorage()->updateDataset($dataset);
    }

    /**
     * @return bool
     */
    public function canTruncate()
    {
        return $this->canTruncate;
    }

    public function deleteDataset(OpendataDataset $dataset)
    {
        if (!$this->canDeleteDataset($dataset)) {
            throw new ForbiddenException($this->getItemName(), 'edit');
        }

        return $this->getStorage()->deleteDataset($dataset);
    }

    public function canDeleteDataset(OpendataDataset $dataset)
    {
        if (!$this->canEdit()) {
            return false;
        }

        if (!$this->canTruncate() && $dataset->getCreator() != eZUser::currentUserID()) {
            return false;
        }

        return true;
    }

    public function truncate($context)
    {
        if (!$this->canTruncate()) {
            throw new ForbiddenException($this->getItemName(), 'edit');
        }

        return $this->getStorage()->truncate($context);
    }

    /**
     * True se il dataset non ha ancora nessuna riga salvata per questo context.
     * Bypassa volutamente lo storage chain (solr incluso): la sorgente di
     * verita' sul conteggio righe e' il DB, non serve interrogare altro.
     */
    public function isEmpty($context)
    {
        return (new OpendataDatasetDBStorage())->count($context) === 0;
    }

    public function truncateByCreator($creatorId, $context)
    {
        if (!$this->canEdit()) {
            throw new ForbiddenException($this->getItemName(), 'edit');
        }

        return $this->getStorage()->deleteByCreator(eZUser::currentUserID(), $context);
    }

    public function getDataset($guid, $context)
    {
        if (!$this->canRead()) {
            throw new ForbiddenException($this->getItemName(), 'read');
        }

        return $this->getStorage()->getDataset($guid, $context);
    }

    /**
     * @return bool
     */
    public function canRead()
    {
        return $this->canRead;
    }

    public function hasAttribute($key)
    {
        return in_array($key, $this->attributes());
    }

    public function attributes()
    {
        return [
            'is_api_enabled',
            'item_name',
            'views',
            'fields',
            'settings',
            'can_edit',
            'can_truncate',
        ];
    }

    public function attribute($property)
    {
        switch ($property) {
            case 'is_api_enabled':
                return $this->isApiEnabled();

            case 'item_name':
                return $this->getItemName();

            case 'views':
                return $this->getViews();

            case 'fields':
                return $this->getFields();

            case 'settings':
                return [
                    'facets' => (array)$this->getFacetsSettings(),
                    'calendar' => (array)$this->getCalendarSettings(),
                    'table' => (array)$this->getTableSettings(),
                    'chart' => $this->getChartSettings(),
                    'counter' => $this->getCounterSettings(),
                    'search_form' => $this->isEnabledSearchInput(),
                ];

            case 'can_edit':
                return $this->canEdit();

            case 'can_truncate':
                return $this->canTruncate();
        }

        eZDebug::writeNotice("Attribute $property does not exist", get_called_class());

        return false;
    }

    /**
     * @return bool
     */
    public function isApiEnabled()
    {
        return $this->apiEnabled === 'true' || $this->apiEnabled === true;
    }

    /**
     * @return string[]
     */
    public function getViews()
    {
        if ($this->openingView && in_array($this->openingView, $this->views)){
            usort($this->views, function ($a, $b) {
                if ($b !== $this->openingView){
                    return -1;
                }
                return 1;
            });
        }
        return $this->views;
    }

    /**
     * @return array
     */
    public function getFacetsSettings()
    {
        return $this->facetsSettings;
    }

    /**
     * @return array
     */
    public function getCalendarSettings()
    {
        return $this->calendarSettings;
    }

    /**
     * @return array
     */
    public function getTableSettings()
    {
        return $this->tableSettings;
    }

    /**
     * @return array
     */
    public function getChartSettings()
    {
        return $this->chartSettings;
    }

    /**
     * @return array
     */
    public function getCounterSettings()
    {
        return $this->counterSettings;
    }

    /**
     * @param bool $canEdit
     */
    public function setCanEdit($canEdit)
    {
        $this->canEdit = $canEdit;
    }

    public function canEditDataset(OpendataDataset $dataset)
    {
        if (!$this->canEdit()) {
            return false;
        }

        if (!$this->canTruncate() && $dataset->getCreator() != eZUser::currentUserID()) {
            return false;
        }

        return true;
    }

    /**
     * @param bool $canRead
     */
    public function setCanRead($canRead)
    {
        $this->canRead = $canRead;
    }

    /**
     * @param bool $canTruncate
     */
    public function setCanTruncate($canTruncate)
    {
        $this->canTruncate = $canTruncate;
    }

    public function jsonSerialize()
    {
        return [
            'apiEnabled' => $this->isApiEnabled(),
            'extraUsers' => $this->getExtraUsers(),
            'itemName' => $this->getItemName(),
            'views' => $this->getViews(),
            'fields' => $this->getFields(),
            'facetsSettings' => $this->getFacetsSettings(),
            'isEnabledSearchInput' => $this->isEnabledSearchInput(),
            'calendarSettings' => $this->getCalendarSettings(),
            'tableSettings' => $this->getTableSettings(),
            'chartSettings' => $this->getChartSettings(),
            'counterSettings' => $this->getCounterSettings(),
            'openingView' => $this->getOpeningView(),
        ];
    }

    /**
     * @return mixed
     */
    public function getExtraUsers()
    {
        if (is_array($this->extraUsers)) {
            foreach ($this->extraUsers as $index => $extraUser) {
                $user = eZUser::fetch((int)$extraUser['id']);
                if ($user instanceof eZUser) {
                    if (!isset($extraUser['name'])) {
                        $this->extraUsers[$index]['name'] = $user->attribute('login');
                    }
                } else {
                    unset($this->extraUsers[$index]);
                }
            }
        }
        return $this->extraUsers;
    }

    /**
     * @param $properties
     * @return OpendataDatasetDefinition
     */
    public function merge($properties)
    {
        $properties = array_merge($this->properties, $properties);

        return new self($properties);
    }

    /**
     * @param array $data
     * @param eZContentObjectAttribute $context
     * @return OpendataDataset
     */
    public function create(array $data, $context)
    {
        foreach ($this->getFields() as $field) {
            if ($field['required'] === 'true' && !isset($data[$field['identifier']])) {
                throw new InvalidArgumentException("Field {$field['identifier']} is required");
            }
            if ($field['type'] == 'checkbox' && !empty($data[$field['identifier']])) {
                $data[$field['identifier']] = explode(",", $data[$field['identifier']]);
            }
            if (OpendataDatasetNumberNormalizer::supports($field['type'])
                && isset($data[$field['identifier']])
                && trim((string)$data[$field['identifier']]) !== '') {
                try {
                    $data[$field['identifier']] = OpendataDatasetNumberNormalizer::normalize(
                        $field['type'],
                        $data[$field['identifier']]
                    );
                } catch (InvalidArgumentException $e) {
                    $label = !empty($field['label']) ? $field['label'] : $field['identifier'];
                    throw new InvalidArgumentException("$label: " . $e->getMessage(), 0, $e);
                }
            }
            if (($field['type'] == 'date' || $field['type'] == 'datetime')
                && isset($data[$field['identifier']])
                && trim((string)$data[$field['identifier']]) !== '') {
                $momentFormat = $field['type'] == 'date'
                    ? ($field['date_format'] ?? '')
                    : ($field['datetime_format'] ?? '');
                if ($momentFormat !== '') {
                    try {
                        OpendataDatasetDateValidator::validate(
                            $data[$field['identifier']],
                            OCCustomSearchableField::convertMomentFormatToPhp($momentFormat),
                            $momentFormat
                        );
                    } catch (InvalidArgumentException $e) {
                        $label = !empty($field['label']) ? $field['label'] : $field['identifier'];
                        throw new InvalidArgumentException("$label: " . $e->getMessage(), 0, $e);
                    }
                }
            }
            if (!empty($field['enum'])) {
                $enum = OpendataDatasetDefinition::parseEnumConfiguration($field['enum']);
                if (!empty(array_diff($data[$field['identifier']], $enum))) {
                    throw new InvalidArgumentException("Invalid data in field {$field['identifier']}");
                }
            }
        }
        return new OpendataDataset($data, $context, $this);
    }

    public static function parseEnumConfiguration($enum)
    {
        return explode("\n", $enum);
    }

    /**
     * From csv string to array
     * @param $definition array Geo field definition
     * @param $data string Source string value
     * @return array
     */
    public static function explodeGeoValue(array $definition, $data)
    {
        $longitude = $latitude = false;
        if (isset($definition['geo_separator'])) {
            $separator = isset($definition['geo_separator']) ? $definition['geo_separator'] : '|';
            [$longitude, $latitude] = explode($separator, $data, 2);
        }else{
            $format = isset($definition['geo_format']) ? $definition['geo_format'] : OpendataDatasetFieldDefinitionConnector::DEFAULT_GEO_FORMAT;
            $latPosition = strpos($format, '%latitude');
            $lngPosition = strpos($format, '%longitude');
            $format = str_replace(['%latitude', '%longitude'], '%f', $format);
            $dataParsed = sscanf($data, $format);
            if (count($dataParsed) == 2 && is_float($dataParsed[0]) && is_float($dataParsed[1])) {
                if ($latPosition < $lngPosition) {
                    $latitude = $dataParsed[0];
                    $longitude = $dataParsed[1];
                } else {
                    $longitude = $dataParsed[0];
                    $latitude = $dataParsed[1];
                }
            }
        }

        if ($longitude && $latitude) {
            return [
                'longitude' => $longitude,
                'latitude' => $latitude,
            ];
        }
        return [];
    }

    /**
     * From array to csv string
     * @param $definition array Geo field definition
     * @param $data array Exploded geo value
     * @return string
     */
    public static function implodeGeoValue(array $definition, array $data)
    {
        if (isset($definition['geo_separator'])) {
            $separator = isset($definition['geo_separator']) ? $definition['geo_separator'] : '|';
            return implode($separator, [
                $data['longitude'],
                $data['latitude'],
            ]);
        }else{
            $format = isset($definition['geo_format']) ? $definition['geo_format'] : OpendataDatasetFieldDefinitionConnector::DEFAULT_GEO_FORMAT;
            return str_replace(['%latitude', '%longitude'], [$data['latitude'], $data['longitude']], $format);
        }
    }

    /**
     * From csv string to array
     * @param $definition array Geo field definition
     * @param $data string Source string value
     * @return array
     */
    public static function explodeUrlWithLabelValue(array $definition, $data)
    {
        $url = $label = null;
        $aElement = simplexml_load_string($data);
        if ($aElement instanceof SimpleXMLElement) {
            $label = (string)$aElement;
            $url = (string)$aElement['href'];
        }
        return [
            'url' => $url,
            'label' => $label,
        ];
    }

    /**
     * From array to csv string
     * @param $definition array Geo field definition
     * @param $data array Exploded value
     * @return string
     */
    public static function implodeUrlWithLabelValue(array $definition, array $data)
    {
        return sprintf('<a href="%s">%s</a>', $data['url'], $data['label']);
    }

    /**
     * @param $data
     * @return float
     */
    public static function floatValue($data)
    {
        $data = str_replace(",",".",$data);
        $data = preg_replace('/\.(?=.*\.)/', '', $data);
        return floatval($data);
    }

    private function normalizeFields()
    {
        if (is_array($this->fields)){
            foreach ($this->fields as $index => $field){
                if (is_numeric($field['identifier'])) {
                    $this->fields[$index]['identifier'] = 'col_' . $field['identifier'];
                }
                $this->fields[$index]['js_label'] = str_replace(
                    ['"', "'"],
                    ["&quot;", "&apos;"],
                    htmlspecialchars($this->fields[$index]['label'] ?? $this->fields[$index]['identifier'])
                );
            }
        }
    }

    /**
     * Le impostazioni di visualizzazione (filtri, tabella, calendario, contatore) puntano ai campi per identificatore:
     * se la definizione dei campi cambia, i riferimenti a campi che non esistono più restano orfani, la tabella non ha
     * colonne e il form delle impostazioni non è validabile (il valore salvato non è tra le opzioni).
     * Li rimuove; se la tabella resta senza campi da mostrare ripiega su tutti i campi.
     */
    private function removeStaleFieldReferences()
    {
        if (!is_array($this->fields) || empty($this->fields)) {
            return;
        }

        $identifiers = array_column($this->fields, 'identifier');
        $onlyExisting = function ($values) use ($identifiers) {
            return array_values(array_intersect((array)$values, $identifiers));
        };

        if (is_array($this->facetsSettings)) {
            $this->facetsSettings = $onlyExisting($this->facetsSettings);
        }

        if (is_array($this->tableSettings) && isset($this->tableSettings['show_fields'])) {
            $showFields = $onlyExisting($this->tableSettings['show_fields']);
            $this->tableSettings['show_fields'] = empty($showFields) ? array_values($identifiers) : $showFields;
        }

        if (is_array($this->calendarSettings)) {
            foreach (['start_date_field', 'end_date_field'] as $key) {
                if (isset($this->calendarSettings[$key]) && !in_array($this->calendarSettings[$key], $identifiers)) {
                    unset($this->calendarSettings[$key]);
                }
            }
            foreach (['text_fields', 'text_labels'] as $key) {
                if (isset($this->calendarSettings[$key])) {
                    $this->calendarSettings[$key] = $onlyExisting($this->calendarSettings[$key]);
                }
            }
        }

        if (is_array($this->counterSettings)
            && isset($this->counterSettings['select_field'])
            && !in_array($this->counterSettings['select_field'], $identifiers)
        ) {
            unset($this->counterSettings['select_field']);
        }
    }

    public function isEnabledSearchInput(): bool
    {
        return $this->isEnabledSearchInput === 'true' || $this->isEnabledSearchInput === true;
    }

    public function getOpeningView(): ?string
    {
        return $this->openingView;
    }
}
