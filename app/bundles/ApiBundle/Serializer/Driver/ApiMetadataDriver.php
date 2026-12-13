<?php

namespace Mautic\ApiBundle\Serializer\Driver;

use JMS\Serializer\Metadata\ClassMetadata;
use JMS\Serializer\Metadata\PropertyMetadata;
use Metadata\Driver\DriverInterface;

final class ApiMetadataDriver implements DriverInterface
{
    private ?ClassMetadata $metadata = null;

    /**
     * @var PropertyMetadata[]
     */
    private array $properties = [];

    private string $groupPrefix = '';

    private string $defaultVersion = '1.0';

    private ?string $currentPropertyName = null;

    /**
     * @throws \ReflectionException
     */
    public function loadMetadataForClass(\ReflectionClass $class): ClassMetadata
    {
        if ($class->hasMethod('loadApiMetadata')) {
            $this->metadata = new ClassMetadata($class->getName());

            $class->getMethod('loadApiMetadata')->invoke(null, $this);

            $metadata = $this->metadata;

            $this->resetDefaults();

            return $metadata;
        }

        return new ClassMetadata($class->getName());
    }

    private function resetDefaults(): void
    {
        $this->metadata       = null;
        $this->properties     = [];
        $this->defaultVersion = '1.0';
        $this->groupPrefix    = '';
    }

    /**
     * Set the root (base key).
     */
    public function setRoot(string $root): static
    {
        $this->metadata->xmlRootName = $root;

        return $this;
    }

    /**
     * Set prefix for the List and Details groups.
     */
    public function setGroupPrefix(string $name): static
    {
        $this->groupPrefix = $name;

        return $this;
    }

    /**
     * Set the default version for the properties if different than 1.0.
     */
    public function setDefaultVersion(string $version): static
    {
        $this->defaultVersion = $version;

        return $this;
    }

    /**
     * Create a new property.
     */
    public function createProperty(?string $name): static
    {
        $this->properties[$name] ??= new PropertyMetadata($this->metadata->name, $name);

        $this->currentPropertyName = $name;

        return $this;
    }

    /**
     * Add property and set default version and Details group.
     */
    public function addProperty(string $name, ?string $serializedName = null, bool $useGetter = false): static
    {
        if (empty($name)) {
            return $this;
        }

        $this->createProperty($name);

        if ($useGetter && !$this->properties[$name]->getter) {
            $this->properties[$name]->getter = 'get'.ucfirst($name);
        }

        $this->properties[$name]->serializedName = $serializedName ?? $name;

        if ($this->defaultVersion) {
            // Set the default version
            $this->setSinceVersion($this->defaultVersion);
        }

        $this->addGroup($this->groupPrefix.'Details');

        return $this;
    }

    /**
     * Create properties.
     */
    public function addProperties(array $properties, bool $addToListGroup = false, bool $useGetter = false): static
    {
        foreach ($properties as $prop) {
            if (!empty($prop)) {
                $serializedName = null;
                if (is_array($prop)) {
                    [$prop, $serializedName] = $prop;
                }
                $this->addProperty($prop, $serializedName, $useGetter);

                if ($addToListGroup) {
                    $this->inListGroup();
                }
            }
        }

        return $this;
    }

    /**
     * Create properties and add to the List group.
     */
    public function addListProperties(array $properties): static
    {
        $this->addProperties($properties, true);

        return $this;
    }

    public function setSinceVersion(string $version, ?string $property = null): static
    {
        $property ??= $this->getCurrentPropertyName();

        $this->properties[$property]->sinceVersion = $version;

        return $this;
    }

    public function setUntilVersion(string $version, ?string $property = null): static
    {
        $property ??= $this->getCurrentPropertyName();

        $this->properties[$property]->untilVersion = $version;

        return $this;
    }

    public function setSerializedName(string $name, ?string $property = null): static
    {
        $property ??= $this->getCurrentPropertyName();

        $this->properties[$property]->serializedName = $name;

        return $this;
    }

    /**
     * Set the groups a property belongs to.
     *
     * @param string|string[] $groups
     */
    public function setGroups(string|array $groups, ?string $property = null): static
    {
        if (!is_array($groups)) {
            $groups = [$groups];
        }

        $property ??= $this->getCurrentPropertyName();

        $this->properties[$property]->groups = $groups;

        return $this;
    }

    /**
     * Add a group the property belongs to.
     */
    public function addGroup(string $group, string|true|null $property = null): static
    {
        if (true === $property) {
            foreach ($this->properties as $prop => $metadata) {
                $this->addGroup($group, $prop);
            }
        } else {
            $property ??= $this->getCurrentPropertyName();

            $this->properties[$property]->groups[] = $group;
        }

        return $this;
    }

    /**
     * Add property to the List group.
     */
    public function inListGroup(): static
    {
        $this->properties[$this->currentPropertyName]->groups[] =
            $this->groupPrefix.'List';

        return $this;
    }

    /**
     * Set max depth for the property if an association.
     */
    public function setMaxDepth(int $depth, ?string $property = null): static
    {
        $property ??= $this->getCurrentPropertyName();

        $this->properties[$property]->maxDepth = (int) $depth;

        return $this;
    }

    /**
     * Push the properties into ClassMetadata.
     */
    public function build(): void
    {
        foreach ($this->properties as $prop) {
            $this->metadata->addPropertyMetadata($prop);
        }

        $this->currentPropertyName = null;
        $this->properties          = [];
    }

    /**
     * @throws \Exception
     */
    private function getCurrentPropertyName(): string
    {
        if (empty($this->currentPropertyName)) {
            throw new \Exception('Current property is not set');
        }

        return $this->currentPropertyName;
    }
}
