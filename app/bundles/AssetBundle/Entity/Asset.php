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
use Mautic\AssetBundle\Helper\ZipContainerMimeTypeDetector;
use Mautic\AssetBundle\Validator\Constraints\Upload;
use Mautic\CategoryBundle\Entity\Category;
use Mautic\CoreBundle\Entity\FormEntity;
use Mautic\CoreBundle\Entity\IdentifierInterface;
use Mautic\CoreBundle\Entity\UuidInterface;
use Mautic\CoreBundle\Entity\UuidTrait;
use Mautic\CoreBundle\Helper\FileHelper;
use Mautic\CoreBundle\Validator\SafeRemoteUrl;
use Mautic\ProjectBundle\Entity\ProjectTrait;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\HttpFoundation\File\Exception\FileNotFoundException;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Constraints\Sequentially;

#[ORM\Entity(repositoryClass: AssetRepository::class)]
#[ORM\Table(name: self::TABLE_NAME)]
#[ORM\Index(name: 'asset_alias_search', columns: ['alias'])]
#[ORM\ChangeTrackingPolicy('DEFERRED_EXPLICIT')]
#[ApiResource(
    operations: [
        new GetCollection(security: "is_granted('asset:assets:viewown')"),
        new Post(security: "is_granted('asset:assets:create')"),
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
#[Upload]
#[ORM\AssociationOverrides([new ORM\AssociationOverride(
    name: 'projects',
    joinColumns: [new ORM\JoinColumn(name: 'asset_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')],
    inverseJoinColumns: [new ORM\JoinColumn(name: 'project_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')],
    joinTable: new ORM\JoinTable(name: 'asset_projects_xref'),
)])]
class Asset extends FormEntity implements UuidInterface, IdentifierInterface
{
    use UuidTrait;

    use ProjectTrait;

    public const string ENTITY_NAME = 'asset';

    public const string TABLE_NAME = 'assets';

    #[Groups(['asset:read', 'download:read', 'email:read'])]
    #[ORM\Id]
    #[ORM\Column(type: 'integer', options: ['unsigned' => true])]
    #[ORM\GeneratedValue]
    private ?int $id = null;

    #[Groups(['asset:read', 'asset:write', 'download:read', 'email:read'])]
    #[ORM\Column(type: 'string', length: 191)]
    private ?string $title = null;

    #[Groups(['asset:read', 'asset:write', 'download:read', 'email:read'])]
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $description = null;

    #[Groups(['asset:read', 'asset:write', 'download:read', 'email:read'])]
    #[ORM\Column(name: 'storage_location', type: Types::STRING, length: 191, nullable: true)]
    private ?string $storageLocation = 'local';

    #[Groups(['asset:read', 'asset:write', 'download:read', 'email:read'])]
    #[ORM\Column(type: Types::STRING, length: 191, nullable: true)]
    private ?string $path = null;

    #[Groups(['asset:read', 'asset:write', 'download:read', 'email:read'])]
    #[Sequentially(constraints: [
        new Assert\Url(message: 'mautic.asset.validation.error.url', requireTld: false),
        new SafeRemoteUrl(),
    ])]
    #[ORM\Column(name: 'remote_path', type: Types::TEXT, nullable: true)]
    private ?string $remotePath = null;

    #[Groups(['asset:read', 'asset:write', 'download:read', 'email:read'])]
    #[ORM\Column(name: 'original_file_name', type: Types::TEXT, nullable: true)]
    private ?string $originalFileName = null;

    private ?File $file = null;

    /**
     * Holds upload directory.
     */
    private ?string $uploadDir = null;

    /**
     * Holds max size of uploaded file.
     */
    private int|float|null $maxSize = null;

    /**
     * Temporary location when asset file is beeing updated.
     * We need to keep the old file till we are sure the new
     * one is stored correctly.
     */
    private ?string $temp = null;

    /**
     * Temporary ID used for file upload and validations
     * before the actual ID is known.
     */
    private ?string $tempId = null;

    /**
     * Temporary file name used for file upload and validations
     * before the actual ID is known.
     */
    private ?string $tempName = null;

    #[Groups(['asset:read', 'asset:write', 'download:read', 'email:read'])]
    #[ORM\Column(type: Types::STRING, length: 191, nullable: true)]
    private ?string $alias = null;

    #[Groups(['asset:read', 'asset:write', 'download:read', 'email:read'])]
    #[ORM\Column(name: 'lang', type: Types::STRING, length: 191)]
    private string $language = 'en';

    #[Groups(['asset:read', 'asset:write', 'download:read', 'email:read'])]
    #[ORM\Column(name: 'publish_up', type: 'datetime', nullable: true)]
    private ?\DateTimeInterface $publishUp = null;

    #[Groups(['asset:read', 'asset:write', 'download:read', 'email:read'])]
    #[ORM\Column(name: 'publish_down', type: 'datetime', nullable: true)]
    private ?\DateTimeInterface $publishDown = null;

    #[Groups(['asset:read', 'asset:write', 'download:read', 'email:read'])]
    #[ORM\Column(name: 'download_count', type: Types::INTEGER)]
    private int $downloadCount = 0;

    #[Groups(['asset:read', 'asset:write', 'download:read', 'email:read'])]
    #[ORM\Column(name: 'unique_download_count', type: Types::INTEGER)]
    private int $uniqueDownloadCount = 0;

    #[Groups(['asset:read', 'asset:write', 'download:read', 'email:read'])]
    #[ORM\Column(type: Types::INTEGER)]
    private int $revision = 1;

    #[Groups(['asset:read', 'asset:write', 'download:read', 'email:read'])]
    #[ORM\ManyToOne(targetEntity: Category::class, cascade: ['detach'])]
    #[ORM\JoinColumn(name: 'category_id', onDelete: 'SET NULL')]
    private ?Category $category = null;

    #[Groups(['asset:read', 'asset:write', 'download:read', 'email:read'])]
    #[ORM\Column(type: Types::STRING, length: 191, nullable: true)]
    private ?string $extension = null;

    #[Groups(['asset:read', 'asset:write', 'download:read', 'email:read'])]
    #[ORM\Column(type: Types::STRING, length: 191, nullable: true)]
    private ?string $mime = null;

    #[Groups(['asset:read', 'asset:write', 'download:read', 'email:read'])]
    #[ORM\Column(type: Types::INTEGER, nullable: true)]
    private ?int $size = null;

    #[Groups(['asset:read', 'asset:write', 'download:read', 'email:read'])]
    private ?string $downloadUrl = null;

    #[Groups(['asset:read', 'asset:write', 'download:read', 'email:read'])]
    #[ORM\Column(type: Types::BOOLEAN, nullable: true)]
    private ?bool $disallow = true;

    /**
     * Whether a download is linked to the contact who downloads it. New assets start from the global setting.
     */
    #[Groups(['asset:read', 'asset:write'])]
    #[ORM\Column(name: 'track_downloads', type: Types::BOOLEAN, options: ['default' => true])]
    private bool $trackDownloads = true;

    public function __construct()
    {
        $this->initializeProjects();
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

    public function __clone()
    {
        $this->id = null;

        parent::__clone();
    }

    public function getId(): ?int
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

    public function getFile(): ?File
    {
        // if file is not set, try to find it at temp folder
        if ($this->isLocal() && !$this->file instanceof File) {
            $tempFile = $this->loadFile(true);

            if ($tempFile) {
                $this->setFile($tempFile);
            }
        }

        return $this->file;
    }

    public function setTitle(?string $title): static
    {
        $this->isChanged('title', $title);
        $this->title = $title;

        return $this;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function getExtension(): ?string
    {
        return $this->extension;
    }

    public function setExtension(?string $extension): void
    {
        $this->extension = $extension;
    }

    public function getMime(): ?string
    {
        return $this->mime;
    }

    public function setMime(?string $mime): void
    {
        $this->mime = $mime;
    }

    public function setOriginalFileName(?string $originalFileName): static
    {
        $this->isChanged('originalFileName', $originalFileName);
        $this->originalFileName = $originalFileName;

        return $this;
    }

    public function getOriginalFileName(): ?string
    {
        return $this->originalFileName;
    }

    public function setStorageLocation(string $storageLocation): static
    {
        $this->isChanged('storageLocation', $storageLocation);
        $this->storageLocation = $storageLocation;

        return $this;
    }

    public function getStorageLocation(): string
    {
        return $this->storageLocation ?? 'local';
    }

    public function setPath(?string $path): self
    {
        $this->isChanged('path', $path);
        $this->path = $path;

        return $this;
    }

    public function getPath(): ?string
    {
        return $this->path;
    }

    public function setRemotePath(?string $remotePath): self
    {
        $this->isChanged('remotePath', $remotePath);
        $this->remotePath = $remotePath;

        return $this;
    }

    public function getRemotePath(): ?string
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

    public function setPublishUp(?\DateTimeInterface $publishUp): static
    {
        $this->isChanged('publishUp', $publishUp);
        $this->publishUp = $publishUp;

        return $this;
    }

    public function getPublishUp(): ?\DateTimeInterface
    {
        return $this->publishUp;
    }

    public function setPublishDown(?\DateTimeInterface $publishDown): static
    {
        $this->isChanged('publishDown', $publishDown);
        $this->publishDown = $publishDown;

        return $this;
    }

    public function getPublishDown(): ?\DateTimeInterface
    {
        return $this->publishDown;
    }

    public function setDownloadCount(int $downloadCount): static
    {
        $this->downloadCount = $downloadCount;

        return $this;
    }

    public function getDownloadCount(): int
    {
        return $this->downloadCount;
    }

    public function setRevision(int $revision): static
    {
        $this->revision = $revision;

        return $this;
    }

    public function getRevision(): int
    {
        return $this->revision;
    }

    public function setLanguage(string $language): static
    {
        $this->isChanged('language', $language);
        $this->language = $language;

        return $this;
    }

    public function getLanguage(): string
    {
        return $this->language;
    }

    public function setCategory(?Category $category = null): static
    {
        $this->isChanged('category', $category);
        $this->category = $category;

        return $this;
    }

    public function getCategory(): ?Category
    {
        return $this->category;
    }

    public function setUniqueDownloadCount(int $uniqueDownloadCount): static
    {
        $this->uniqueDownloadCount = $uniqueDownloadCount;

        return $this;
    }

    public function getUniqueDownloadCount(): int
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
            if (null === $this->title && $this->file instanceof UploadedFile) {
                $this->setTitle($this->file->getClientOriginalName());
            }

            $filename  = sha1(uniqid((string) mt_rand(), true));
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
        $this->setSize(is_numeric($fileInfo['size']) ? (int) $fileInfo['size'] : null);
    }

    /**
     * Remove a file.
     *
     * @param bool $temp Whether the file is a regular uploaded file or temporary
     */
    public function removeUpload(bool $temp = false): void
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
     */
    protected function getUploadDir(): string
    {
        if ($this->uploadDir) {
            return $this->uploadDir;
        }

        return 'media/files';
    }

    public function setUploadDir(?string $uploadDir): static
    {
        $this->uploadDir = $uploadDir;

        return $this;
    }

    /**
     * Returns maximal uploadable size in bytes.
     * If not set, 6000000 is default.
     */
    protected function getMaxSize(): int|float
    {
        if ($this->maxSize) {
            return $this->maxSize;
        }

        return 6_000_000;
    }

    public function setMaxSize(int|float|null $maxSize): static
    {
        $this->maxSize = $maxSize;

        return $this;
    }

    /**
     * Returns file extension.
     */
    public function getFileType(): ?string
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
            curl_exec($ch);

            // build an array of handy info
            $fileInfo['mime']      = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
            $fileInfo['extension'] = $this->getFileType();
            $fileInfo['size']      = curl_getinfo($ch, CURLINFO_CONTENT_LENGTH_DOWNLOAD);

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
    public function loadFile(bool $temp = false): ?File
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
     */
    public function getFilePath(): ?string
    {
        return $this->isRemote() ? $this->remotePath : $this->getAbsolutePath();
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): void
    {
        $this->description = $description;
    }

    public function setTempId(?string $tempId): static
    {
        $this->tempId = $tempId;

        return $this;
    }

    public function getTempId(): ?string
    {
        return $this->tempId;
    }

    public function setTempName(?string $tempName): static
    {
        $this->tempName = $tempName;

        return $this;
    }

    public function getTempName(): ?string
    {
        return $this->tempName;
    }

    public function getSize(bool $humanReadable = true, bool $forceUpdate = false, string $inUnit = ''): string|int|null
    {
        if (empty($this->size) || $forceUpdate) {
            // Try to fetch it
            if ($this->isRemote()) {
                $ch = $this->buildRemoteCurl();
                curl_setopt($ch, CURLOPT_HEADER, true);
                curl_setopt($ch, CURLOPT_NOBODY, true);

                curl_exec($ch);

                $this->setSize((int) round(curl_getinfo($ch, CURLINFO_CONTENT_LENGTH_DOWNLOAD)));
            }

            if (null === $this->loadFile()) {
                return 0;
            }

            $this->setSize((int) round($this->loadFile()->getSize()));
        }

        return ($humanReadable) ? static::convertBytesToHumanReadable($this->size, $inUnit) : $this->size;
    }

    public function setSize(?int $size): static
    {
        $this->size = $size;

        return $this;
    }

    /**
     * Get value from PHP configuration with special handling of -1.
     */
    public static function getIniValue(string $setting, bool $convertToBytes = true): int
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

    public static function convertBytesToHumanReadable(int|float $size, string $unit = ''): string
    {
        [$number, $unit] = self::convertBytesToUnit($size, $unit);

        // Format number
        $number = number_format($number, 2);

        // Remove trailing .00
        $number = str_contains($number, '.') ? rtrim(rtrim($number, '0'), '.') : $number;

        return $number.' '.$unit;
    }

    /**
     * @return array{int|float, string}
     */
    public static function convertBytesToUnit(int|float $size, string $unit = ''): array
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

    public function getDownloadUrl(): ?string
    {
        return $this->downloadUrl;
    }

    public function setDownloadUrl(?string $downloadUrl): static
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

    public function getDisallow(): ?bool
    {
        return $this->disallow;
    }

    public function setDisallow(bool $disallow): void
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
        curl_exec($ch);

        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($httpCode < 200 || $httpCode >= 300) {
            return '';
        }

        $contentTypes = explode(',', (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE));
        $mimeType     = end($contentTypes);

        return $this->extractMimeType($mimeType);
    }

    /**
     * @param bool $inspectZipContainer whether a generic zip result may
     *                                  be resolved by inspecting the zip
     *                                  container. Callers gate this to
     *                                  allowed zip-based document
     *                                  extensions, so a .zip (or other
     *                                  unallowed-suffix) URL is never
     *                                  promoted to a document type and
     *                                  no extra reads are spent on it.
     */
    public function getRemoteMimeTypeFromMagicBytes(bool $inspectZipContainer = true): string
    {
        if (!$this->remotePath) {
            return '';
        }

        // One deadline for the whole sequence (sample, optional size
        // HEAD, container inspection): each transfer is capped at ten
        // seconds, but without a shared deadline a slow host could
        // hold a worker for the sum of all of them.
        $deadline = microtime(true) + 15.0;

        // Sample enough of the file for magic-bytes detection to see the
        // container structure of zip-based documents (OOXML, ODF, EPUB):
        // a 1 KiB prefix only shows the zip signature. The transfer is
        // capped at the sample size even if the server ignores the range
        // request, so a large or endless body cannot consume unbounded
        // worker time or memory during validation.
        $sampleSize = 65536;
        $sample     = $this->fetchRemoteRange(0, $sampleSize, $deadline);

        if (null === $sample || '' === $sample['data']) {
            return '';
        }

        $mimeType = $this->extractMimeType((string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($sample['data']));

        if (!in_array($mimeType, ['application/zip', 'application/x-zip', 'application/x-zip-compressed'], true)) {
            return $mimeType;
        }

        if (!$inspectZipContainer) {
            return $mimeType;
        }

        // A generic zip result does not prove the file is a plain zip:
        // the identifying entries of a real document can sit beyond the
        // sampled prefix (a spreadsheet may store a large thumbnail
        // before its workbook entries). Inspect the container structure
        // with bounded range requests instead of trusting the declared
        // Content-Type or assuming a larger prefix would be enough.
        //
        // Limitation, by design: container inspection needs the server
        // to honour Range requests and to report the total size. A
        // server that ignores Range, or sends a chunked body with no
        // length a HEAD can supply, cannot be inspected within the
        // transfer cap; such files stay generic zip and are rejected
        // unless zip itself is allowed (fail closed).
        $fileSize = $sample['totalSize'];

        if (null === $fileSize && strlen($sample['data']) >= $sampleSize) {
            $head = $this->getRemoteFileSize($deadline, $sample);

            if (null !== $head && $this->sameRepresentation($sample, $head)) {
                $fileSize = $head['totalSize'];
            }
        }

        if (null !== $fileSize && $fileSize <= strlen($sample['data'])) {
            // The sample already holds the complete file (a small
            // document can still detect as generic zip, e.g. one
            // written with data descriptors): inspect the buffered
            // bytes, no further requests needed.
            $buffer = substr($sample['data'], 0, $fileSize);

            return ZipContainerMimeTypeDetector::detect(
                static fn (int $offset, int $length): ?string => substr($buffer, $offset, $length),
                $fileSize
            ) ?? $mimeType;
        }

        if (null === $fileSize) {
            if (strlen($sample['data']) < $sampleSize) {
                // Shorter than the sample cap with no reported size:
                // the transfer ended at end of file, so this is the
                // complete file and can be inspected from the buffer.
                $buffer = $sample['data'];

                return ZipContainerMimeTypeDetector::detect(
                    static fn (int $offset, int $length): ?string => substr($buffer, $offset, $length),
                    strlen($buffer)
                ) ?? $mimeType;
            }

            return $mimeType;
        }

        // Every inspection read is bound to the representation the
        // sample came from: same effective URL (after redirects), an
        // If-Range validator when the server gave a usable one, and a
        // consistency check on total size and validators in every
        // response. A file replaced mid-validation, or a host
        // answering ranges inconsistently, yields no classification
        // rather than one assembled from different versions.
        $representation = $sample;
        $consistent     = true;
        $fetchRange     = function (int $offset, int $length) use ($deadline, $fileSize, &$representation, &$consistent): ?string {
            if (!$consistent) {
                return null;
            }

            $range = $this->fetchRemoteRange(
                $offset,
                $length,
                $deadline,
                $representation['effectiveUrl'],
                $representation['ifRange']
            );

            if (null === $range || !$this->sameRepresentation($representation, $range)
                || (null !== $range['totalSize'] && $range['totalSize'] !== $fileSize)) {
                $consistent = false;

                return null;
            }

            return $range['data'];
        };

        $containerMimeType = ZipContainerMimeTypeDetector::detect($fetchRange, $fileSize);

        return $consistent ? ($containerMimeType ?? $mimeType) : $mimeType;
    }

    /**
     * Whether two responses describe the same representation, as far
     * as their validators can show. A validator present in both must
     * match; the effective URL must match when both are known.
     *
     * @param array{etag: string|null, lastModified: string|null, effectiveUrl: string|null} $first
     * @param array{etag: string|null, lastModified: string|null, effectiveUrl: string|null} $second
     */
    private function sameRepresentation(array $first, array $second): bool
    {
        foreach (['etag', 'lastModified', 'effectiveUrl'] as $key) {
            if (null !== $first[$key] && null !== $second[$key] && $first[$key] !== $second[$key]) {
                return false;
            }
        }

        return true;
    }

    /**
     * Fetches a bounded byte range of the remote file.
     *
     * Returns null when the transfer fails, the server does not honour
     * the range, or the returned Content-Range does not describe
     * exactly the bytes received, so a truncated or mislabelled prefix
     * is never classified as if it were the requested sample. Stopping
     * at the cap is the one expected transfer error: libcurl reports
     * it as CURLE_WRITE_ERROR because the write callback refuses
     * further data.
     *
     * @return array{data: string, totalSize: int|null, etag: string|null, lastModified: string|null, effectiveUrl: string|null, ifRange: string|null}|null
     */
    private function fetchRemoteRange(int $offset, int $length, ?float $deadline = null, ?string $url = null, ?string $ifRange = null): ?array
    {
        $chunk        = '';
        $totalSize    = null;
        $contentSize  = null;
        $rangeStart   = null;
        $rangeEnd     = null;
        $etag         = null;
        $lastModified = null;

        $ch = $this->buildRemoteCurl($url, $deadline);
        curl_setopt($ch, CURLOPT_RANGE, $offset.'-'.($offset + $length - 1));

        if (null !== $ifRange) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['If-Range: '.$ifRange]);
        }

        curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function ($ch, string $header) use (&$totalSize, &$contentSize, &$rangeStart, &$rangeEnd, &$etag, &$lastModified): int {
            if (str_starts_with($header, 'HTTP/')) {
                // A redirect starts a new response; only its headers count.
                $totalSize    = null;
                $contentSize  = null;
                $rangeStart   = null;
                $rangeEnd     = null;
                $etag         = null;
                $lastModified = null;
            } elseif (preg_match('/^Content-Range:\s*bytes\s+(\d+)-(\d+)\/(\d+|\*)/i', $header, $matches)) {
                $rangeStart = (int) $matches[1];
                $rangeEnd   = (int) $matches[2];
                $totalSize  = '*' === $matches[3] ? null : (int) $matches[3];
            } elseif (preg_match('/^Content-Length:\s*(\d+)/i', $header, $matches)) {
                $contentSize = (int) $matches[1];
            } elseif (preg_match('/^ETag:\s*(.+?)\s*$/i', $header, $matches)) {
                $etag = $matches[1];
            } elseif (preg_match('/^Last-Modified:\s*(.+?)\s*$/i', $header, $matches)) {
                $lastModified = $matches[1];
            }

            return strlen($header);
        });
        curl_setopt($ch, CURLOPT_WRITEFUNCTION, static function ($ch, string $data) use (&$chunk, $length): int {
            $remaining = $length - strlen($chunk);

            if ($remaining <= 0) {
                return 0;
            }

            $chunk .= substr($data, 0, $remaining);

            return strlen($chunk) >= $length ? 0 : strlen($data);
        });

        $transferOk = curl_exec($ch);
        $capReached = strlen($chunk) >= $length;
        $httpCode   = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if (false === $transferOk && !($capReached && CURLE_WRITE_ERROR === curl_errno($ch))) {
            return null;
        }

        // 206 means the range was honoured -- but only trust it when
        // Content-Range says the response starts where we asked and
        // covers exactly the bytes received. A 200 for a range
        // starting at 0 is still the requested prefix (the server
        // ignored the range and the write callback capped it); a 200
        // for any other offset would be the wrong bytes entirely
        // (including an If-Range mismatch, where the representation
        // changed and the server correctly sends the whole new file).
        if (206 === $httpCode) {
            if ($rangeStart !== $offset || null === $rangeEnd
                || $rangeEnd - $rangeStart + 1 !== strlen($chunk)
                || $rangeEnd > $offset + $length - 1
                || (null !== $totalSize && $rangeEnd >= $totalSize)) {
                return null;
            }
        } elseif (200 === $httpCode && 0 === $offset) {
            $totalSize = $contentSize;
        } else {
            return null;
        }

        // Fewer bytes than requested is only complete at end of file.
        if (strlen($chunk) < $length && null !== $totalSize && $offset + strlen($chunk) < $totalSize) {
            return null;
        }

        $effectiveUrl = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);

        return [
            'data'         => $chunk,
            'totalSize'    => $totalSize,
            'etag'         => $etag,
            'lastModified' => $lastModified,
            'effectiveUrl' => is_string($effectiveUrl) && '' !== $effectiveUrl ? $effectiveUrl : null,
            // If-Range needs a strong ETag; a weak one (W/...) or a
            // date is still compared response-to-response above, but
            // only a strong ETag or a Last-Modified date is sent back.
            'ifRange'      => null !== $etag && !str_starts_with($etag, 'W/') ? $etag : $lastModified,
        ];
    }

    /**
     * @param array{effectiveUrl: string|null, ifRange: string|null} $sample
     *
     * @return array{totalSize: int, etag: string|null, lastModified: string|null, effectiveUrl: string|null}|null
     */
    private function getRemoteFileSize(?float $deadline = null, ?array $sample = null): ?array
    {
        $etag         = null;
        $lastModified = null;

        $ch = $this->buildRemoteCurl($sample['effectiveUrl'] ?? null, $deadline);
        curl_setopt($ch, CURLOPT_HEADER, true);
        curl_setopt($ch, CURLOPT_NOBODY, true);
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function ($ch, string $header) use (&$etag, &$lastModified): int {
            if (str_starts_with($header, 'HTTP/')) {
                $etag         = null;
                $lastModified = null;
            } elseif (preg_match('/^ETag:\s*(.+?)\s*$/i', $header, $matches)) {
                $etag = $matches[1];
            } elseif (preg_match('/^Last-Modified:\s*(.+?)\s*$/i', $header, $matches)) {
                $lastModified = $matches[1];
            }

            return strlen($header);
        });
        curl_exec($ch);

        $httpCode      = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $fileSize      = curl_getinfo($ch, CURLINFO_CONTENT_LENGTH_DOWNLOAD);
        $effectiveUrl  = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);

        if ($httpCode < 200 || $httpCode >= 300 || $fileSize <= 0) {
            return null;
        }

        return [
            'totalSize'    => (int) $fileSize,
            'etag'         => $etag,
            'lastModified' => $lastModified,
            'effectiveUrl' => is_string($effectiveUrl) && '' !== $effectiveUrl ? $effectiveUrl : null,
        ];
    }

    private function extractMimeType(string $mimeType): string
    {
        return trim(explode(';', $mimeType)[0]);
    }

    private function buildRemoteCurl(?string $url = null, ?float $deadline = null): \CurlHandle
    {
        $ch = curl_init($url ?? $this->remotePath);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)');

        // Ten seconds per transfer at most, and never past the shared
        // validation deadline when one is set.
        $timeoutMs = 10000;

        if (null !== $deadline) {
            $timeoutMs = min($timeoutMs, (int) (($deadline - microtime(true)) * 1000));
        }

        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT_MS, max(1, min(5000, $timeoutMs)));
        curl_setopt($ch, CURLOPT_TIMEOUT_MS, max(1, $timeoutMs));

        return $ch;
    }
}
