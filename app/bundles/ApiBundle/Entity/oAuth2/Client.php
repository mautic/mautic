<?php

namespace Mautic\ApiBundle\Entity\oAuth2;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use FOS\OAuthServerBundle\Model\Client as BaseClient;
use Mautic\CoreBundle\Entity\IdentifierInterface;
use Mautic\UserBundle\Entity\Role;
use Mautic\UserBundle\Entity\User;
use OAuth2\OAuth2;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: ClientRepository::class)]
#[ORM\Table(name: 'oauth2_clients')]
#[ORM\Index(name: 'client_id_search', columns: ['random_id'])]
#[ORM\ChangeTrackingPolicy('DEFERRED_EXPLICIT')]
class Client extends BaseClient implements IdentifierInterface
{
    /**
     * @var int
     */
    #[ORM\Id]
    #[ORM\Column(type: 'integer', options: ['unsigned' => true])]
    #[ORM\GeneratedValue]
    protected $id;

    /**
     * @var string
     */
    #[Assert\NotBlank(message: 'mautic.core.name.required')]
    #[ORM\Column(type: 'string', length: 191)]
    protected $name;

    /**
     * @var ArrayCollection<int, User>
     */
    #[ORM\ManyToMany(targetEntity: User::class, fetch: 'EXTRA_LAZY')]
    #[ORM\JoinTable(name: 'oauth2_user_client_xref')]
    #[ORM\JoinColumn(name: 'client_id', nullable: false, onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
    protected $users;

    /**
     * @var ArrayCollection
     */
    protected $authCodes;

    #[ORM\Column(name: 'random_id', type: 'string', length: 191)]
    protected ?string $randomId = null;

    #[ORM\Column(type: 'string', length: 191)]
    protected ?string $secret = null;

    /**
     * @var array<string>
     */
    #[Assert\NotBlank(message: 'mautic.api.client.redirecturis.notblank')]
    #[ORM\Column(name: 'redirect_uris', type: 'array')]
    protected array $redirectUris = [];

    /**
     * @var array<string>
     */
    #[ORM\Column(name: 'allowed_grant_types', type: 'array')]
    protected array $allowedGrantTypes;

    #[ORM\ManyToOne(targetEntity: Role::class, cascade: ['persist'])]
    #[ORM\JoinColumn(name: 'role_id')]
    protected ?Role $role = null;

    public ?int $deletedId = null;

    public function __construct()
    {
        parent::__construct();

        $this->allowedGrantTypes = [
            OAuth2::GRANT_TYPE_AUTH_CODE,
            OAuth2::GRANT_TYPE_REFRESH_TOKEN,
        ];

        $this->users     = new ArrayCollection();
        $this->authCodes = new ArrayCollection();
    }

    /**
     * @var array
     */
    protected $changes;

    protected function isChanged(string $prop, mixed $val): void
    {
        $getter  = 'get'.ucfirst($prop);
        $current = $this->{$getter}();
        if ($current != $val) {
            $this->changes[$prop] = [$current, $val];
        }
    }

    public function getChanges(): array
    {
        return $this->changes;
    }

    /**
     * @return int
     */
    public function getId()
    {
        return $this->id;
    }

    public function setName(?string $name): static
    {
        $this->isChanged('name', $name);

        $this->name = $name;

        return $this;
    }

    /**
     * @return string
     */
    public function getName()
    {
        return $this->name;
    }

    public function setRedirectUris(array $redirectUris): void
    {
        $this->isChanged('redirectUris', $redirectUris);

        $this->redirectUris = $redirectUris;
    }

    public function addAuthCode(AuthCode $authCodes): static
    {
        $this->authCodes[] = $authCodes;

        return $this;
    }

    public function removeAuthCode(AuthCode $authCodes): void
    {
        $this->authCodes->removeElement($authCodes);
    }

    /**
     * @return ArrayCollection
     */
    public function getAuthCodes()
    {
        return $this->authCodes;
    }

    /**
     * Determines if a client attempting API access is already authorized by the user.
     *
     * @return bool
     */
    public function isAuthorizedClient(User $user)
    {
        return $this->users->contains($user);
    }

    public function addUser(User $users): static
    {
        $this->users[] = $users;

        return $this;
    }

    public function removeUser(User $users): void
    {
        $this->users->removeElement($users);
    }

    /**
     * @return Collection<int, User>
     */
    public function getUsers(): Collection
    {
        return $this->users;
    }

    /**
     * Add Authorization Grant Type.
     */
    public function addGrantType(string $grantType): self
    {
        $this->allowedGrantTypes[] = $grantType;

        return $this;
    }

    public function getRole(): ?Role
    {
        return $this->role;
    }

    public function setRole(Role $role): void
    {
        $this->role = $role;
    }
}
