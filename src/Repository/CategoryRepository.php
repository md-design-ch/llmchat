<?php
namespace App\Repository;

use App\Entity\Category;
use App\Entity\Document;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Category> */
class CategoryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Category::class);
    }

    /** @return list<Category> */
    public function forOwner(User $owner): array
    {
        return $this->createQueryBuilder('c')
            ->addSelect('LOWER(c.name) AS HIDDEN sort_name')
            ->where('c.owner = :owner')->setParameter('owner', $owner)
            ->orderBy('sort_name', 'ASC')
            ->getQuery()->getResult();
    }

    /**
     * Only the owner's categories among the submitted IDs; unknown or foreign IDs are dropped.
     *
     * @param array<mixed> $ids
     * @return list<Category>
     */
    public function ownedByIds(User $owner, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map(
            static fn ($id): int => is_scalar($id) && ctype_digit((string) $id) ? (int) $id : 0,
            $ids,
        ))));
        if ($ids === []) {
            return [];
        }

        return $this->findBy(['owner' => $owner, 'id' => $ids]);
    }

    public function findOwnedByName(User $owner, string $name): ?Category
    {
        return $this->createQueryBuilder('c')
            ->where('c.owner = :owner')->andWhere('LOWER(c.name) = LOWER(:name)')
            ->setParameter('owner', $owner)->setParameter('name', $name)
            ->setMaxResults(1)->getQuery()->getOneOrNullResult();
    }

    /** @return array<int, int> category ID => number of the owner's books in it */
    public function bookCounts(User $owner): array
    {
        $rows = $this->getEntityManager()->createQuery(
            'SELECT c.id AS id, COUNT(d.id) AS books FROM '.Document::class.' d JOIN d.categories c '
            .'WHERE d.owner = :owner GROUP BY c.id'
        )->setParameter('owner', $owner)->getArrayResult();

        return array_column(array_map(static fn (array $row): array => [(int) $row['id'], (int) $row['books']], $rows), 1, 0);
    }

    /** Collapses whitespace; null when the result is empty or too long to keep. */
    public static function normalizeName(mixed $name): ?string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', is_scalar($name) ? (string) $name : ''));

        return $name === '' || mb_strlen($name) > Category::MAX_NAME ? null : $name;
    }
}
