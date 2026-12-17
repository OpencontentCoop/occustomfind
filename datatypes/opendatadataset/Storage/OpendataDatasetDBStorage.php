<?php

class OpendataDatasetDBStorage implements OpendataDatasetStorageInterface
{
    public function __construct()
    {
        eZDB::setErrorHandling(eZDB::ERROR_HANDLING_EXCEPTIONS);
    }

    public function updateDataset(OpendataDataset $dataset)
    {
        return $this->createDataset($dataset);
    }

    public function createDataset(OpendataDataset $dataset)
    {
        $row = new OcOpendataDataset([
            'repository' => $this->getRepositoryIdentifier($dataset->getContext()),
            'guid' => $dataset->getGuid(),
            'created_at' => $dataset->getCreatedAt(),
            'modified_at' => $dataset->getModifiedAt(),
            'creator' => $dataset->getCreator(),
            'data' => json_encode($dataset->getData()),
        ]);
        $row->store();

        return $dataset;
    }

    private function getRepositoryIdentifier(eZContentObjectAttribute $attribute)
    {
        return 'dataset-' . $attribute->attribute('contentclass_attribute_identifier') . '-' . $attribute->attribute('contentobject_id');
    }

    public function count(eZContentObjectAttribute $context)
    {
        return (int)OcOpendataDataset::count(OcOpendataDataset::definition(), ['repository' => $this->getRepositoryIdentifier($context)]);
    }

    /**
     * Guid delle righe del dataset, opzionalmente solo quelle che iniziano con $guidPrefix.
     * Legge dal DB (sorgente di verita'), non dalla chain; usa l'indice della chiave primaria (repository, guid).
     *
     * @param eZContentObjectAttribute $context
     * @param string $guidPrefix
     * @return string[]
     */
    public function listGuids(eZContentObjectAttribute $context, $guidPrefix = '')
    {
        $db = eZDB::instance();
        $sql = "SELECT guid FROM ocopendatadataset WHERE repository = '"
            . $db->escapeString($this->getRepositoryIdentifier($context)) . "'";
        if ($guidPrefix !== '') {
            $like = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $guidPrefix);
            $sql .= " AND guid LIKE '" . $db->escapeString($like) . "%' ESCAPE '!'";
        }

        return array_map('strval', array_column($db->arrayQuery($sql), 'guid'));
    }

    public function deleteDataset(OpendataDataset $dataset)
    {
        $row = OcOpendataDataset::fetchObject(OcOpendataDataset::definition(), null, ['repository' => $this->getRepositoryIdentifier($dataset->getContext()), 'guid' => $dataset->getGuid()], true);
        if ($row instanceof OcOpendataDataset) {
            $row->remove();
        }
    }

    public function truncate(eZContentObjectAttribute $context)
    {
        OcOpendataDataset::removeObject(OcOpendataDataset::definition(), ['repository' => $this->getRepositoryIdentifier($context)]);
    }

    public function getDataset($guid, eZContentObjectAttribute $context)
    {
        $row = OcOpendataDataset::fetchObject(OcOpendataDataset::definition(), null, ['repository' => $this->getRepositoryIdentifier($context), 'guid' => $guid], true);
        if ($row instanceof OcOpendataDataset) {
            $data = json_decode($row->attribute('data'), true);
            $dataset = new OpendataDataset($data, $context, $context->content());
            $dataset->setGuid($row->attribute('guid'));
            $dataset->setCreatedAt($row->attribute('created_at'));
            $dataset->setModifiedAt($row->attribute('modified_at'));
            $dataset->setCreator($row->attribute('creator'));

            return $dataset;
        }

        throw new Exception("Dataset $guid not found");
    }

    public function deleteByCreator($creatorId, eZContentObjectAttribute $context)
    {
        OcOpendataDataset::removeObject(OcOpendataDataset::definition(), [
            'repository' => $this->getRepositoryIdentifier($context),
            'creator' => $creatorId
        ]);

        return true;
    }
}