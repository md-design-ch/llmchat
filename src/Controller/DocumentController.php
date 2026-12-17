<?php
namespace App\Controller;

use App\Entity\Category;
use App\Entity\Document;
use App\Entity\User;
use App\Message\IngestDocument;
use App\Repository\CategoryRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

class DocumentController extends AbstractController
{
    #[Route('/chat/library', name: 'library_index', methods: ['GET'])]
    public function index(Request $request, EntityManagerInterface $em, CategoryRepository $categoryRepository): Response
    {
        /** @var User $user */
        $user = $this->getUser();
        $categories = $categoryRepository->forOwner($user);
        $filter = $this->filterFromRequest($request->query->get('category'), $categories);
        $query = mb_substr(trim((string) $request->query->get('q')), 0, 100);

        $qb = $em->getRepository(Document::class)->createQueryBuilder('d')
            ->where('d.owner = :owner')->setParameter('owner', $user)
            ->orderBy('d.createdAt', 'DESC');
        if ($filter instanceof Category) {
            $qb->andWhere(':category MEMBER OF d.categories')->setParameter('category', $filter);
        } elseif ($filter === 'none') {
            $qb->andWhere('d.categories IS EMPTY');
        }
        if ($query !== '') {
            $qb->andWhere('LOWER(d.originalName) LIKE :q OR LOWER(d.displayName) LIKE :q OR LOWER(d.bookTitle) LIKE :q')
                ->setParameter('q', '%'.addcslashes(mb_strtolower($query), '%_\\').'%');
        }
        /** @var list<Document> $documents */
        $documents = $qb->getQuery()->getResult();

        $counts = $em->createQuery(
            'SELECT COUNT(d.id) AS total, SUM(CASE WHEN d.categories IS EMPTY THEN 1 ELSE 0 END) AS uncategorized, '
            ."SUM(CASE WHEN d.status IN ('queued', 'processing') THEN 1 ELSE 0 END) AS pending "
            .'FROM '.Document::class.' d WHERE d.owner = :owner'
        )->setParameter('owner', $user)->getSingleResult();

        return $this->render('library/index.html.twig', [
            'documents' => $documents,
            'has_pending' => (int) $counts['pending'] > 0,
            'categories' => $categories,
            'category_counts' => $categoryRepository->bookCounts($user),
            'total_count' => (int) $counts['total'],
            'uncategorized_count' => (int) $counts['uncategorized'],
            'filter' => $filter,
            'filter_param' => $filter instanceof Category ? $filter->getId() : $filter,
            'query' => $query,
        ]);
    }

    #[Route('/chat/library/upload', name: 'library_upload', methods: ['POST'])]
    public function upload(Request $request, EntityManagerInterface $em, MessageBusInterface $bus, CategoryRepository $categoryRepository, string $uploadDir): Response
    {
        if (!$this->isCsrfTokenValid('upload-pdf', (string) $request->request->get('_token'))) throw $this->createAccessDeniedException();
        $file = $request->files->get('pdf');
        if (!$file instanceof UploadedFile || !$file->isValid() || $file->getSize() > 100 * 1024 * 1024 || $file->getMimeType() !== 'application/pdf') { $this->addFlash('error', 'Choose a valid PDF up to 100 MB.'); return $this->redirectToRoute('library_index'); }
        if (!is_dir($uploadDir) && !mkdir($uploadDir, 0770, true) && !is_dir($uploadDir)) throw new \RuntimeException('Cannot create upload directory.');
        $stored = bin2hex(random_bytes(20)).'.pdf'; $file->move($uploadDir, $stored);
        /** @var User $user */ $user = $this->getUser(); $document = new Document($user, $file->getClientOriginalName(), $stored);
        $name = trim((string) $request->request->get('name'));
        if ($name !== '') {
            $document->setDisplayName(mb_substr($name, 0, 120));
        }
        $document->setCategories($categoryRepository->ownedByIds($user, $request->request->all('categories')));
        $em->persist($document); $em->flush();
        try {
            $bus->dispatch(new IngestDocument((int) $document->getId()));
            $this->addFlash('success', 'Book uploaded and queued for background processing.');
        } catch (\Throwable $e) {
            $document->setStatus('failed')->setError(mb_substr($e->getMessage(), 0, 2000));
            $em->flush();
            $this->addFlash('error', 'The book was saved, but it could not be queued.');
        }

        return $this->redirectToRoute('library_index');
    }

    #[Route('/chat/library/{id}/name', name: 'library_rename', methods: ['POST'])]
    public function rename(Document $document, Request $request, EntityManagerInterface $em): Response
    {
        /** @var User $user */
        $user = $this->getUser();
        if ($document->getOwner()->getId() !== $user->getId()) {
            throw $this->createNotFoundException();
        }
        if (!$this->isCsrfTokenValid('rename-document-'.$document->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $name = trim((string) $request->request->get('name'));
        $document->setDisplayName($name === '' ? null : mb_substr($name, 0, 120));
        $em->flush();
        $this->addFlash('success', $name === '' ? 'Name cleared.' : sprintf('Book renamed to “%s”.', $document->getDisplayName()));

        return $this->redirectToRoute('library_index', $this->returnParameters($request));
    }

    #[Route('/chat/library/{id}/categories', name: 'library_assign_categories', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function assignCategories(Document $document, Request $request, EntityManagerInterface $em, CategoryRepository $categoryRepository): Response
    {
        /** @var User $user */
        $user = $this->getUser();
        if ($document->getOwner()->getId() !== $user->getId()) {
            throw $this->createNotFoundException();
        }
        if (!$this->isCsrfTokenValid('document-categories-'.$document->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $selected = $categoryRepository->ownedByIds($user, $request->request->all('categories'));
        // A new category can be created right from the book, without leaving the list.
        $newName = trim((string) $request->request->get('new_category'));
        if ($newName !== '') {
            $name = CategoryRepository::normalizeName($newName);
            if ($name === null) {
                $this->addFlash('error', sprintf('Category names can have up to %d characters.', Category::MAX_NAME));

                return $this->redirectToRoute('library_index', $this->returnParameters($request));
            }
            $category = $categoryRepository->findOwnedByName($user, $name);
            if ($category === null) {
                $category = new Category($user, $name);
                $em->persist($category);
            }
            if (!in_array($category, $selected, true)) {
                $selected[] = $category;
            }
        }

        $document->setCategories($selected);
        $em->flush();
        $names = array_map(static fn (Category $category): string => $category->getName(), $selected);
        $this->addFlash('success', $names === []
            ? sprintf('“%s” now has no category.', $document->getLabel())
            : sprintf('“%s” is now in: %s.', $document->getLabel(), implode(', ', $names)));

        return $this->redirectToRoute('library_index', $this->returnParameters($request));
    }

    #[Route('/chat/library/{id}/delete', name: 'library_delete', methods: ['POST'])]
    public function delete(Document $document, Request $request, EntityManagerInterface $em, string $uploadDir): Response
    {
        /** @var User $user */
        $user = $this->getUser();
        if ($document->getOwner()->getId() !== $user->getId()) {
            throw $this->createNotFoundException();
        }
        if (!$this->isCsrfTokenValid('delete-document-'.$document->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $storedName = $document->getStoredName();
        $em->remove($document);
        $em->flush();

        $fileRemoved = preg_match('/^[a-f0-9]{40}\.pdf$/D', $storedName) === 1;
        $path = rtrim($uploadDir, '/').'/'.$storedName;
        if ($fileRemoved && is_file($path)) {
            $fileRemoved = unlink($path);
        }

        if ($fileRemoved) {
            $this->addFlash('success', 'Book, extracted chunks and uploaded PDF deleted.');
        } else {
            $this->addFlash('error', 'Book and extracted chunks deleted, but the uploaded PDF could not be removed from storage.');
        }

        return $this->redirectToRoute('library_index', $this->returnParameters($request));
    }

    /**
     * The active filter: a Category, 'none' for uncategorized books, or null for all books.
     *
     * @param list<Category> $categories the owner's categories; IDs outside them show all books
     */
    private function filterFromRequest(mixed $value, array $categories): Category|string|null
    {
        if ($value === 'none') {
            return 'none';
        }
        foreach ($categories as $category) {
            if (is_scalar($value) && (string) $category->getId() === (string) $value) {
                return $category;
            }
        }

        return null;
    }

    /** Keeps the list on the category and search the user was looking at after a form post. */
    private function returnParameters(Request $request): array
    {
        $parameters = [];
        $category = (string) $request->request->get('return_category');
        if ($category === 'none' || ctype_digit($category)) {
            $parameters['category'] = $category;
        }
        $query = mb_substr(trim((string) $request->request->get('return_q')), 0, 100);
        if ($query !== '') {
            $parameters['q'] = $query;
        }

        return $parameters;
    }
}
