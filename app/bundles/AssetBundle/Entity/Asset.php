<?php

namespace Mautic\AssetBundle\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Mautic\ApiBundle\Serializer\Driver\ApiMetadataDriver;
use Mautic\AssetBundle\ApiPlatform\AssetProcessor;
use Mautic\AssetBundle\Validator\Constraints\Upload;
use Mautic\CategoryBundle\Entity\Category;
use Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder;
use Mautic\CoreBundle\DTO\AllowedRemoteDomains;
use Mautic\CoreBundle\Entity\FormEntity;
use Mautic\CoreBundle\Entity\UuidInterface;
use Mautic\CoreBundle\Entity\UuidTrait;
use Mautic\CoreBundle\Helper\FileHelper;
use Mautic\CoreBundle\Validator\SafeRemoteUrl;
use Mautic\ProjectBundle\Entity\ProjectTrait;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\HttpFoundation\File\Exception\FileNotFoundException;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Constraints\Sequentially;
use Symfony\Component\Validator\Mapping\ClassMetadata;

#[ApiResource(
    operations: [
        new GetCollection(security: "is_granted('asset:assets:viewown')"),
        new Post(security: "is_granted('asset:assets:create')", processor: AssetProcessor::class),
        new Get(security: "is_granted('asset:assets:viewown', object)"),
        new Put(security: "is_granted('asset:assets:editown', object)"),
        new Patch(security: "is_granted('asset:assets:editother', object)"),
        new Delete(security: "is_granted('asset:assets:deleteown', object)"),
    ],
    normalizationContext: [
        'groups'                  => ['asset:read'],
        'swagger_definition_name' => 'Read',
        'api_included'            => ['category'],
    ],
    denormalizationContext: [
        'groups'                  => ['asset:write'],
        'swagger_definition_name' => 'Write',
    ]
)]
class Asset extends FormEntity implements UuidInterface
{
    use UuidTrait;

    use ProjectTrait;

    public const ENTITY_NAME = 'asset';

    public const TABLE_NAME = 'assets';

    /**
     * How long all requests for the data of a remote file may take together.
     */
    protected const MAX_REMOTE_LOOKUP_SECONDS = 15;

    /**
     * How much all answers to the requests for the data of a remote file may send together.
     */
    private const MAX_REMOTE_LOOKUP_BYTES = 65_536;

    private const MAX_REMOTE_REDIRECTS = 20;

    private const UNKNOWN_REMOTE_SIZE = -1.0;

    /**
     * @var int|null
     */
    #[Groups(['asset:read', 'download:read', 'email:read'])]
    private $id;

    /**
     * @var string|null
     */
    #[Groups(['asset:read', 'asset:write', 'download:read', 'email:read'])]
    private $title;

    /**
     * @var string|null
     */
    #[Groups(['asset:read', 'asset:write', 'download:read', 'email:read'])]
    private $description;

    /**
     * @var string|null
     */
    #[Groups(['asset:read', 'asset:write', 'download:read', 'email:read'])]
    private $storageLocation = 'local';

    /**
     * @var string|null
     */
    #[Groups(['asset:read', 'asset:write', 'download:read', 'email:read'])]
    private $path;

    /**
     * @var string|null
     */
    #[Groups(['asset:read', 'asset:write', 'download:read', 'email:read'])]
    #[Sequentially([
        new Assert\Url(message: 'mautic.asset.validation.error.url'),
        new SafeRemoteUrl(),
    ])]
    private $remotePath;

    /**
     * @var string|null
     */
    #[Groups(['asset:read', 'asset:write', 'download:read', 'email:read'])]
    private $originalFileName;

    /**
     * @var File|null
     */
    private $file;

    /**
     * Holds upload directory.
     */
    private $uploadDir;

    /**
     * Holds max size of uploaded file.
     *
     * @var float
     */
    private $maxSize;

    /**
     * Temporary location when asset file is beeing updated.
     * We need to keep the old file till we are sure the new
     * one is stored correctly.
     */
    private $temp;

    /**
     * Temporary ID used for file upload and validations
     * before the actual ID is known.
     */
    private $tempId;

    /**
     * Temporary file name used for file upload and validations
     * before the actual ID is known.
     */
    private $tempName;

    /**
     * @var string|null
     */
    #[Groups(['asset:read', 'asset:write', 'download:read', 'email:read'])]
    private $alias;

    /**
     * @var string
     */
    #[Groups(['asset:read', 'asset:write', 'download:read', 'email:read'])]
    private $language = 'en';

    /**
     * @var \DateTimeInterface|null
     */
    #[Groups(['asset:read', 'asset:write', 'download:read', 'email:read'])]
    private $publishUp;

    /**
     * @var \DateTimeInterface|null
     */
    #[Groups(['asset:read', 'asset:write', 'download:read', 'email:read'])]
    private $publishDown;

    /**
     * @var int
     */
    #[Groups(['asset:read', 'asset:write', 'download:read', 'email:read'])]
    private $downloadCount = 0;

    /**
     * @var int
     */
    #[Groups(['asset:read', 'asset:write', 'download:read', 'email:read'])]
    private $uniqueDownloadCount = 0;

    /**
     * @var int
     */
    #[Groups(['asset:read', 'asset:write', 'download:read', 'email:read'])]
    private $revision = 1;

    /**
     * @var Category|null
     */
    #[Groups(['asset:read', 'asset:write', 'download:read', 'email:read'])]
    private $category;

    /**
     * @var string|null
     */
    #[Groups(['asset:read', 'asset:write', 'download:read', 'email:read'])]
    private $extension;

    /**
     * @var string|null
     */
    #[Groups(['asset:read', 'asset:write', 'download:read', 'email:read'])]
    private $mime;

    /**
     * @var int|null
     */
    #[Groups(['asset:read', 'asset:write', 'download:read', 'email:read'])]
    private $size;

    /**
     * @var string|null
     */
    #[Groups(['asset:read', 'asset:write', 'download:read', 'email:read'])]
    private $downloadUrl;

    /**
     * @var bool|null
     */
    #[Groups(['asset:read', 'asset:write', 'download:read', 'email:read'])]
    private $disallow = true;

    /**
     * Whether a download is linked to the contact who downloads it. New assets start from the global setting.
     */
    #[Groups(['asset:read', 'asset:write'])]
    private bool $trackDownloads = true;

    /**
     * Domains the remote file may be requested from, null when every domain is allowed.
     */
    private ?AllowedRemoteDomains $allowedRemoteDomains = null;

    /**
     * Domain that is not allowed and would have got the last remote request, null when there was none.
     */
    private ?string $rejectedRemoteDomain = null;

    public function __construct()
    {
        $this->initializeProjects();
    }

    public static function loadMetadata(ORM\ClassMetadata $metadata): void
    {
        $builder = new ClassMetadataBuilder($metadata);

        $builder->setTable(self::TABLE_NAME)
            ->setCustomRepositoryClass(AssetRepository::class)
            ->addIndex(['alias'], 'asset_alias_search');

        $builder->addIdColumns('title');

        $builder->createField('alias', 'string')
            ->columnName('alias')
            ->nullable()
            ->build();

        $builder->createField('storageLocation', 'string')
            ->columnName('storage_location')
            ->nullable()
            ->build();

        $builder->createField('path', 'string')
            ->nullable()
            ->build();

        $builder->createField('remotePath', Types::TEXT)
            ->columnName('remote_path')
            ->nullable()
            ->build();

        $builder->createField('originalFileName', Types::TEXT)
            ->columnName('original_file_name')
            ->nullable()
            ->build();

        $builder->createField('language', 'string')
            ->columnName('lang')
            ->build();

        $builder->addPublishDates();

        $builder->createField('downloadCount', 'integer')
            ->columnName('download_count')
            ->build();

        $builder->createField('uniqueDownloadCount', 'integer')
            ->columnName('unique_download_count')
            ->build();

        $builder->addField('revision', 'integer');

        $builder->addCategory();

        $builder->createField('extension', 'string')
            ->nullable()
            ->build();

        $builder->createField('mime', 'string')
            ->nullable()
            ->build();

        $builder->createField('size', 'integer')
            ->nullable()
            ->build();

        $builder->createField('disallow', 'boolean')
            ->nullable()
            ->build();

        $builder->createField('trackDownloads', Types::BOOLEAN)
            ->columnName('track_downloads')
            ->option('default', true)
            ->build();

        static::addUuidField($builder);
        self::addProjectsField($builder, 'asset_projects_xref', 'asset_id');
    }

    public static function loadValidatorMetadata(ClassMetadata $metadata): void
    {
        $metadata->addConstraint(new Upload());
    }

    /**
     * Prepares the metadata for API usage.
     */
    public static function loadApiMetadata(ApiMetadataDriver $metadata): void
    {
        $metadata->setGroupPrefix('asset')
            ->addListProperties(
                [
                    'id',
                    'title',
                    'alias',
                    'category',
                    'description',
                ]
            )
            ->addProperties(
                [
                    'language',
                    'publishUp',
                    'publishDown',
                    'downloadCount',
                    'uniqueDownloadCount',
                    'revision',
                    'extension',
                    'mime',
                    'size',
                    'downloadUrl',
                    'storageLocation',
                    'disallow',
                    'trackDownloads',
                ]
            )
            ->build();

        self::addProjectsInLoadApiMetadata($metadata, 'asset');
    }

    /**
     * Clone magic function.
     */
    public function __clone()
    {
        $this->id = null;

        parent::__clone();
    }

    /**
     * @return int|null
     */
    public function getId()
    {
        return $this->id;
    }

    public function setFile(?File $file = null): void
    {
        $this->file = $file;

        // check if we have an old asset path
        if (null !== $this->path) {
            // store the old name to delete after the update
            $this->temp = $this->path;
            $this->path = null;
        }
    }

    /**
     * @return File|null
     */
    public function getFile()
    {
        // if file is not set, try to find it at temp folder
        if ($this->isLocal() && empty($this->file)) {
            $tempFile = $this->loadFile(true);

            if ($tempFile) {
                $this->setFile($tempFile);
            }
        }

        return $this->file;
    }

    /**
     * @param string $title
     */
    public function setTitle($title): static
    {
        $this->isChanged('title', $title);
        $this->title = $title;

        return $this;
    }

    /**
     * @return ?string
     */
    public function getTitle()
    {
        return $this->title;
    }

    /**
     * @return string|null
     */
    public function getExtension()
    {
        return $this->extension;
    }

    /**
     * @param mixed $extension
     */
    public function setExtension($extension): void
    {
        $this->extension = $extension;
    }

    /**
     * @return string|null
     */
    public function getMime()
    {
        return $this->mime;
    }

    /**
     * @param mixed $mime
     */
    public function setMime($mime): void
    {
        $this->mime = $mime;
    }

    /**
     * @param string $originalFileName
     */
    public function setOriginalFileName($originalFileName): static
    {
        $this->isChanged('originalFileName', $originalFileName);
        $this->originalFileName = $originalFileName;

        return $this;
    }

    /**
     * @return string|null
     */
    public function getOriginalFileName()
    {
        return $this->originalFileName;
    }

    /**
     * @param string $storageLocation
     */
    public function setStorageLocation($storageLocation): static
    {
        $this->isChanged('storageLocation', $storageLocation);
        $this->storageLocation = $storageLocation;

        return $this;
    }

    /**
     * @return string|null
     */
    public function getStorageLocation()
    {
        if (null === $this->storageLocation) {
            $this->storageLocation = 'local';
        }

        return $this->storageLocation;
    }

    /**
     * @param ?string $path
     */
    public function setPath($path): self
    {
        $this->isChanged('path', $path);
        $this->path = $path;

        return $this;
    }

    /**
     * @return ?string
     */
    public function getPath()
    {
        return $this->path;
    }

    /**
     * @param ?string $remotePath
     */
    public function setRemotePath($remotePath): self
    {
        $this->isChanged('remotePath', $remotePath);
        $this->remotePath = $remotePath;

        return $this;
    }

    /**
     * @return ?string
     */
    public function getRemotePath()
    {
        return $this->remotePath;
    }

    public function setAlias(?string $alias): self
    {
        $this->isChanged('alias', $alias);
        $this->alias = $alias;

        return $this;
    }

    public function getAlias(): ?string
    {
        return $this->alias;
    }

    /**
     * @param \DateTime $publishUp
     */
    public function setPublishUp($publishUp): static
    {
        $this->isChanged('publishUp', $publishUp);
        $this->publishUp = $publishUp;

        return $this;
    }

    /**
     * @return \DateTimeInterface|null
     */
    public function getPublishUp()
    {
        return $this->publishUp;
    }

    /**
     * @param \DateTimeInterface $publishDown
     */
    public function setPublishDown($publishDown): static
    {
        $this->isChanged('publishDown', $publishDown);
        $this->publishDown = $publishDown;

        return $this;
    }

    /**
     * @return \DateTimeInterface|null
     */
    public function getPublishDown()
    {
        return $this->publishDown;
    }

    /**
     * @param int $downloadCount
     */
    public function setDownloadCount($downloadCount): static
    {
        $this->downloadCount = $downloadCount;

        return $this;
    }

    /**
     * @return int
     */
    public function getDownloadCount()
    {
        return $this->downloadCount;
    }

    /**
     * @param int $revision
     */
    public function setRevision($revision): static
    {
        $this->revision = $revision;

        return $this;
    }

    /**
     * @return int
     */
    public function getRevision()
    {
        return $this->revision;
    }

    /**
     * @param string $language
     */
    public function setLanguage($language): static
    {
        $this->isChanged('language', $language);
        $this->language = $language;

        return $this;
    }

    /**
     * @return string
     */
    public function getLanguage()
    {
        return $this->language;
    }

    public function setCategory(?Category $category = null): static
    {
        $this->isChanged('category', $category);
        $this->category = $category;

        return $this;
    }

    /**
     * @return Category|null
     */
    public function getCategory()
    {
        return $this->category;
    }

    /**
     * @param int $uniqueDownloadCount
     */
    public function setUniqueDownloadCount($uniqueDownloadCount): static
    {
        $this->uniqueDownloadCount = $uniqueDownloadCount;

        return $this;
    }

    /**
     * @return int
     */
    public function getUniqueDownloadCount()
    {
        return $this->uniqueDownloadCount;
    }

    public function setFileNameFromRemote(): void
    {
        $fileName = basename($this->remotePath);

        $this->setOriginalFileName($fileName);

        // set the asset title as original file name if title is missing
        if (null === $this->title) {
            $this->setTitle($fileName);
        }
    }

    public function preUpload(): void
    {
        if (null !== $this->getFile()) {
            // set the asset title as original file name if title is missing
            if (null === $this->title) {
                $this->setTitle($this->file->getClientOriginalName());
            }

            $filename  = sha1(uniqid(mt_rand(), true));
            $extension = $this->getFile()->guessExtension();

            if (empty($extension)) {
                // get it from the original name
                $extension = pathinfo($this->originalFileName, PATHINFO_EXTENSION);
            }
            $this->path = $filename.'.'.$extension;
        } elseif ($this->isRemote() && null !== $this->remotePath) {
            $this->setFileNameFromRemote();
        }
    }

    public function upload(): void
    {
        // the file property can be empty if the field is not required
        if (null === $this->getFile()) {
            // check for the remote and set type data
            if ($this->isRemote()) {
                $this->setFileInfoFromFile();
            }

            return;
        }

        // move takes the target directory and then the
        // target filename to move to
        $this->getFile()->move($this->getUploadDir(), $this->path);
        $filePath = $this->getUploadDir().'/'.$this->temp;

        $this->setFileInfoFromFile();

        // check if we have an old asset
        if (null !== $this->temp && file_exists($filePath)) {
            // delete the old asset
            unlink($filePath);
            // clear the temp asset path
            $this->temp = null;
        }

        // Remove temporary folder and files
        $fs = new Filesystem();
        $fs->remove($this->getAbsoluteTempDir());

        // clean up the file property as you won't need it anymore
        $this->file = null;
    }

    /**
     * Remove a file.
     */
    public function setFileInfoFromFile(): void
    {
        // get some basic information about the file type
        $fileInfo = $this->getFileInfo();

        if (!is_array($fileInfo)) {
            return;
        }

        // set the mime and extension column values
        $this->setExtension($fileInfo['extension']);
        $this->setMime($fileInfo['mime']);
        $this->setSize($fileInfo['size']);
    }

    /**
     * Remove a file.
     *
     * @param bool $temp >> regular uploaded file or temporary
     */
    public function removeUpload($temp = false): void
    {
        if ($temp) {
            $file = $this->getAbsoluteTempPath();
        } else {
            $file = $this->getAbsolutePath();
        }

        if ($file && file_exists($file)) {
            unlink($file);
        }
    }

    /**
     * Returns absolute path to the file.
     *
     * Local assets must stay within the upload dir, so a path resolving outside it is refused.
     */
    public function getAbsolutePath(): ?string
    {
        if (null === $this->path || '' === $this->path || str_contains($this->path, "\0")) {
            return null;
        }

        $uploadDir    = Path::canonicalize($this->getUploadDir());
        $absolutePath = Path::canonicalize($uploadDir.'/'.$this->path);

        // isBasePath() accepts the upload dir itself, which is never an asset.
        if ($absolutePath === $uploadDir || !Path::isBasePath($uploadDir, $absolutePath)) {
            return null;
        }

        return $absolutePath;
    }

    /**
     * Returns absolute path to temporary file.
     */
    public function getAbsoluteTempPath(): ?string
    {
        return null === $this->tempId || null === $this->tempName
            ? null
            : $this->getAbsoluteTempDir().'/'.$this->tempName;
    }

    /**
     * Returns absolute path to temporary file.
     */
    public function getAbsoluteTempDir(): ?string
    {
        return null === $this->tempId
            ? null
            : $this->getUploadDir().'/tmp/'.$this->tempId;
    }

    /**
     * Returns absolute path to upload dir.
     *
     * @return string
     */
    protected function getUploadDir()
    {
        if ($this->uploadDir) {
            return $this->uploadDir;
        }

        return 'media/files';
    }

    /**
     * @param string $uploadDir
     */
    public function setUploadDir($uploadDir): static
    {
        $this->uploadDir = $uploadDir;

        return $this;
    }

    /**
     * Returns maximal uploadable size in bytes.
     * If not set, 6000000 is default.
     *
     * @return float
     */
    protected function getMaxSize()
    {
        if ($this->maxSize) {
            return $this->maxSize;
        }

        return 6_000_000;
    }

    /**
     * @param float $maxSize
     */
    public function setMaxSize($maxSize): static
    {
        $this->maxSize = $maxSize;

        return $this;
    }

    /**
     * Limits the remote requests of this asset to the allowed domains.
     *
     * @param AllowedRemoteDomains|null $allowedRemoteDomains the allowed domains, null when every domain is allowed
     */
    public function setAllowedRemoteDomains(?AllowedRemoteDomains $allowedRemoteDomains): static
    {
        $this->allowedRemoteDomains = $allowedRemoteDomains;

        return $this;
    }

    /**
     * Returns the domain that is not allowed and would have got the last remote request, or null when there was none.
     */
    public function getRejectedRemoteDomain(): ?string
    {
        return $this->rejectedRemoteDomain;
    }

    /**
     * Returns file extension.
     *
     * @return string
     */
    public function getFileType()
    {
        if (!empty($this->extension) && empty($this->changes['originalFileName'])) {
            return $this->extension;
        }

        if ($this->isRemote()) {
            return pathinfo(parse_url($this->remotePath, PHP_URL_PATH), PATHINFO_EXTENSION);
        }

        if (null === $this->loadFile()) {
            return '';
        }

        return $this->loadFile()->guessExtension();
    }

    /**
     * Returns some file info.
     *
     * @return array<string, float|string|false|null>|string
     */
    public function getFileInfo(): array|string
    {
        $fileInfo = [];

        if ($this->isRemote()) {
            $ch = $this->buildRemoteCurl();
            curl_setopt($ch, CURLOPT_HEADER, true);
            curl_setopt($ch, CURLOPT_NOBODY, true);
            $isAnswered = false !== $this->executeRemoteLookup($ch);

            // build an array of handy info
            $fileInfo['mime']      = $isAnswered ? curl_getinfo($ch, CURLINFO_CONTENT_TYPE) : false;
            $fileInfo['extension'] = $this->getFileType();
            $fileInfo['size']      = $isAnswered ? curl_getinfo($ch, CURLINFO_CONTENT_LENGTH_DOWNLOAD) : self::UNKNOWN_REMOTE_SIZE;

            return $fileInfo;
        }

        if (null === $this->loadFile()) {
            return '';
        }

        // return an array of file type info
        $fileInfo['mime']      = $this->loadFile()->getMimeType();
        $fileInfo['extension'] = $this->getFileType();
        $fileInfo['size']      = $this->getSize(false, true);

        return $fileInfo;
    }

    public function getFileMimeType(): ?string
    {
        if ($this->isRemote()) {
            return $this->getRemoteMimeTypeFromHeader();
        }

        $file = $this->loadFile();

        if (null === $file) {
            return '';
        }

        return $file->getMimeType();
    }

    /**
     * Returns icon class based on file type.
     */
    public function getIconClass(): string
    {
        $fileType = $this->getFileType();

        // return missing file icon if file type is empty
        if (!$fileType) {
            return 'ri-prohibited-line';
        }

        $fileTypes = $this->getFileExtensions();

        // Search for icon name by file extension.
        foreach ($fileTypes as $icon => $extensions) {
            if (in_array($fileType, $extensions)) {
                return 'ri-file-'.$icon.'-line';
            }
        }

        // File extension is unknown, display general file icon.
        return 'ri-file-line';
    }

    /**
     * Decides if an asset is image displayable by browser.
     */
    public function isImage(): bool
    {
        $fileType = strtolower($this->getFileType());

        if (!$fileType) {
            return false;
        }

        $imageTypes = ['jpg', 'jpeg', 'png', 'gif'];

        return in_array($fileType, $imageTypes);
    }

    /**
     * Returns array of common extensions.
     *
     * @return array<string, string[]>
     */
    public function getFileExtensions(): array
    {
        return [
            'excel' => [
                'xlsx',
                'xlsm',
                'xlsb',
                'xltx',
                'xltm',
                'xls',
                'xlt',
            ],
            'word' => [
                'doc',
                'docx',
                'docm',
                'dotx',
            ],
            'pdf' => [
                'pdf',
            ],
            'audio' => [
                'mp3',
            ],
            'zip' => [
                'zip',
                'rar',
                'iso',
                'tar',
                'gz',
                '7z',
            ],
            'image' => [
                'jpg',
                'jpeg',
                'png',
                'gif',
                'ico',
                'bmp',
                'psd',
            ],
            'text' => [
                'txt',
                'pub',
            ],
            'code' => [
                'php',
                'js',
                'json',
                'yaml',
                'xml',
                'html',
                'htm',
                'sql',
            ],
            'ppt' => [
                'ppt',
                'pptx',
                'pptm',
                'xps',
                'potm',
                'potx',
                'pot',
                'pps',
                'odp',
            ],
            'video' => [
                'wmv',
                'avi',
                'mp4',
                'mkv',
                'mpeg',
            ],
        ];
    }

    /**
     * Load the file object from it's path.
     */
    public function loadFile($temp = false): ?File
    {
        if ($temp) {
            $path = $this->getAbsoluteTempPath();
        } else {
            $path = $this->getAbsolutePath();
        }

        if (!$path || !file_exists($path)) {
            return null;
        }

        try {
            $file = new File($path);
        } catch (FileNotFoundException) {
            $file = null;
        }

        return $file;
    }

    /**
     * Load the content of the file from its path.
     */
    public function getFileContents(): string|bool
    {
        $path = $this->getFilePath();
        if (null === $path || !file_exists($path)) {
            throw new FileNotFoundException(sprintf('Asset file not found at path: "%s"', (string) $path));
        }

        return file_get_contents($path);
    }

    /**
     * Get the path to the file; a URL if remote or full file path if local.
     *
     * @return string
     */
    public function getFilePath()
    {
        return $this->isRemote() ? $this->remotePath : $this->getAbsolutePath();
    }

    /**
     * @return string|null
     */
    public function getDescription()
    {
        return $this->description;
    }

    /**
     * @param mixed $description
     */
    public function setDescription($description): void
    {
        $this->description = $description;
    }

    /**
     * Set temporary ID.
     *
     * @param string $tempId
     */
    public function setTempId($tempId): static
    {
        $this->tempId = $tempId;

        return $this;
    }

    /**
     * Get temporary ID.
     *
     * @return string
     */
    public function getTempId()
    {
        return $this->tempId;
    }

    /**
     * Set temporary file name.
     *
     * @param string $tempName
     */
    public function setTempName($tempName): static
    {
        $this->tempName = $tempName;

        return $this;
    }

    /**
     * Get temporary file name.
     *
     * @return ?string
     */
    public function getTempName()
    {
        return $this->tempName;
    }

    /**
     * @param bool   $humanReadable
     * @param bool   $forceUpdate
     * @param string $inUnit
     *
     * @return float|string
     */
    public function getSize($humanReadable = true, $forceUpdate = false, $inUnit = '')
    {
        if (empty($this->size) || $forceUpdate) {
            // Try to fetch it
            if ($this->isRemote()) {
                $ch = $this->buildRemoteCurl();
                curl_setopt($ch, CURLOPT_HEADER, true);
                curl_setopt($ch, CURLOPT_NOBODY, true);

                $isAnswered = false !== $this->executeRemoteLookup($ch);

                $this->setSize($isAnswered ? round(curl_getinfo($ch, CURLINFO_CONTENT_LENGTH_DOWNLOAD)) : self::UNKNOWN_REMOTE_SIZE);
            } elseif (null === $this->loadFile()) {
                return 0;
            } else {
                $this->setSize(round($this->loadFile()->getSize()));
            }
        }

        return ($humanReadable) ? static::convertBytesToHumanReadable($this->size, $inUnit) : $this->size;
    }

    /**
     * @param mixed $size
     */
    public function setSize($size): static
    {
        $this->size = $size;

        return $this;
    }

    /**
     * Get value from PHP configuration with special handling of -1.
     *
     * @param string    $setting
     * @param bool|true $convertToBytes
     */
    public static function getIniValue($setting, $convertToBytes = true): int
    {
        $value = ini_get($setting);

        if ('-1' === $value || '0' === $value) {
            return PHP_INT_MAX;
        }

        if ($convertToBytes) {
            $value = FileHelper::convertPHPSizeToBytes($value);
        }

        return (int) $value;
    }

    /**
     * @param string $unit
     */
    public static function convertBytesToHumanReadable($size, $unit = ''): string
    {
        [$number, $unit] = self::convertBytesToUnit($size, $unit);

        // Format number
        $number = number_format($number, 2);

        // Remove trailing .00
        $number = str_contains($number, '.') ? rtrim(rtrim($number, '0'), '.') : $number;

        return $number.' '.$unit;
    }

    /**
     * @param string $unit
     */
    public static function convertBytesToUnit($size, $unit = ''): array
    {
        $unit = strtoupper($unit);

        if ((!$unit && $size >= 1 << 30) || 'GB' === $unit || 'G' === $unit) {
            return [$size / (1 << 30), 'GB'];
        }
        if ((!$unit && $size >= 1 << 20) || 'MB' === $unit || 'M' === $unit) {
            return [$size / (1 << 20), 'MB'];
        }
        if ((!$unit && $size >= 1 << 10) || 'KB' === $unit || 'K' === $unit) {
            return [$size / (1 << 10), 'KB'];
        }

        // Add zero to remove useless .00
        return [$size, 'bytes'];
    }

    /**
     * @return string|null
     */
    public function getDownloadUrl()
    {
        return $this->downloadUrl;
    }

    /**
     * @param string|null $downloadUrl
     */
    public function setDownloadUrl($downloadUrl): static
    {
        $this->downloadUrl = $downloadUrl;

        return $this;
    }

    public function isLocal(): bool
    {
        return 'local' === $this->storageLocation;
    }

    public function isRemote(): bool
    {
        return 'remote' === $this->storageLocation;
    }

    /**
     * @return bool|null
     */
    public function getDisallow()
    {
        return $this->disallow;
    }

    /**
     * @param mixed $disallow
     */
    public function setDisallow($disallow): void
    {
        $this->disallow = $disallow;
    }

    public function getTrackDownloads(): bool
    {
        return $this->trackDownloads;
    }

    public function setTrackDownloads(bool $trackDownloads): self
    {
        $this->isChanged('trackDownloads', $trackDownloads);
        $this->trackDownloads = $trackDownloads;

        return $this;
    }

    /**
     * Returns the public slug for this asset.
     *
     * Uses `{uuid}` as the canonical slug.
     * Falls back to `{id}:{alias}` for backward compatibility.
     *
     * @throws \LogicException if the asset has not been saved yet and has no ID
     */
    public function getSlug(): string
    {
        if (null === $this->id) {
            throw new \LogicException('This asset must be saved before it can be used in a URL.');
        }

        return $this->uuid ?: $this->id.':'.$this->alias;
    }

    public function getRemoteMimeTypeFromHeader(): string
    {
        if (!$this->remotePath) {
            return '';
        }

        $ch = $this->buildRemoteCurl();
        curl_setopt($ch, CURLOPT_HEADER, true);
        curl_setopt($ch, CURLOPT_NOBODY, true);
        $this->executeRemoteLookup($ch);

        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($httpCode < 200 || $httpCode >= 300) {
            return '';
        }

        $contentTypes = explode(',', (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE));
        $mimeType     = end($contentTypes);

        return $this->extractMimeType($mimeType);
    }

    public function getRemoteMimeTypeFromMagicBytes(): string
    {
        if (!$this->remotePath) {
            return '';
        }

        $ch = $this->buildRemoteCurl();
        curl_setopt($ch, CURLOPT_RANGE, '0-1023');

        $chunk = $this->executeRemoteLookup($ch);

        if (false === $chunk) {
            return '';
        }

        $mimeType = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($chunk);

        return $this->extractMimeType($mimeType);
    }

    private function extractMimeType(string $mimeType): string
    {
        return trim(explode(';', $mimeType)[0]);
    }

    private function buildRemoteCurl(): \CurlHandle
    {
        $ch = curl_init($this->remotePath);
        curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)');

        return $ch;
    }

    /**
     * Asks for the data of the remote file and follows the redirects, only to allowed domains when these are checked.
     *
     * All its requests share one limit of time and of bytes. A file that is larger than the limit is cut there.
     *
     * @param \CurlHandle $ch the request to send
     *
     * @return string|false the answer, or false when the request failed, took too long or a domain is not allowed
     */
    private function executeRemoteLookup(\CurlHandle $ch): string|false
    {
        $this->rejectedRemoteDomain = null;

        $url            = (string) $this->remotePath;
        $endTime        = hrtime(true) + static::MAX_REMOTE_LOOKUP_SECONDS * 1_000_000_000;
        $remainingBytes = self::MAX_REMOTE_LOOKUP_BYTES;
        $answer         = '';

        curl_setopt($ch, CURLOPT_WRITEFUNCTION, static function (\CurlHandle $ch, string $data) use (&$remainingBytes, &$answer): int {
            $answer .= substr($data, 0, $remainingBytes);
            $remainingBytes -= min($remainingBytes, strlen($data));

            return $remainingBytes > 0 ? strlen($data) : 0;
        });

        for ($redirects = 0; $redirects <= self::MAX_REMOTE_REDIRECTS; ++$redirects) {
            if (null !== $this->allowedRemoteDomains && !$this->allowedRemoteDomains->isAllowed($url)) {
                $this->rejectedRemoteDomain = AllowedRemoteDomains::getDomain($url) ?: null;

                return false;
            }

            $remainingMilliseconds = intdiv($endTime - hrtime(true), 1_000_000);

            if ($remainingMilliseconds <= 0) {
                return false;
            }

            $answer = '';
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_TIMEOUT_MS, $remainingMilliseconds);
            $isComplete = curl_exec($ch);
            $url        = curl_getinfo($ch, CURLINFO_REDIRECT_URL);

            if (!$url) {
                return $isComplete || $this->isRemoteFileCut($ch) ? $answer : false;
            }
        }

        return false;
    }

    /**
     * Checks whether the last answer was a file, not a redirect, that was cut at the limit of bytes.
     *
     * @param \CurlHandle $ch the request that was sent
     */
    private function isRemoteFileCut(\CurlHandle $ch): bool
    {
        return CURLE_WRITE_ERROR === curl_errno($ch) && 3 !== intdiv(curl_getinfo($ch, CURLINFO_HTTP_CODE), 100);
    }
}
