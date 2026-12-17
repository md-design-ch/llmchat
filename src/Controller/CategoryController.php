<?php
namespace App\Controller;

use App\Entity\Category;
use App\Entity\User;
use App\Repository\CategoryRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

class CategoryController extends AbstractController
{
    #[Route('/chat/library/categories', name: 'library_category_create', methods: ['POST'])]
    public function create(Request $request, CategoryRepository $categories, EntityManagerInterface $em): Response
    {
        if (!$this->isCsrfTokenValid('category-create', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        /** @var User $user */
        $user = $this->getUser();
        $name = CategoryRepository::normalizeName($request->request->get('name'));
        if ($name === null) {
            $this->addFlash('error', sprintf('Enter a category name of up to %d characters.', Category::MAX_NAME));

            return $this->redirectToRoute('library_index');
        }
        $category = $categories->findOwnedByName($user, $name);
        if ($category !== null) {
            $this->addFlash('error', sprintf('The category “%s” already exists.', $category->getName()));

            return $this->redirectToRoute('library_index', ['category' => $category->getId()]);
        }
        $category = new Category($user, $name);
        $em->persist($category);
        $em->flush();
        $this->addFlash('success', sprintf('Category “%s” created. Assign books to it with their Categories button.', $name));

        return $this->redirectToRoute('library_index');
    }

    #[Route('/chat/library/categories/{id}/name', name: 'library_category_rename', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function rename(Category $category, Request $request, CategoryRepository $categories, EntityManagerInterface $em): Response
    {
        $this->denyUnlessOwned($category);
        if (!$this->isCsrfTokenValid('category-rename-'.$category->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $name = CategoryRepository::normalizeName($request->request->get('name'));
        $existing = $name === null ? null : $categories->findOwnedByName($category->getOwner(), $name);
        if ($name === null) {
            $this->addFlash('error', sprintf('Enter a category name of up to %d characters.', Category::MAX_NAME));
        } elseif ($existing !== null && $existing->getId() !== $category->getId()) {
            $this->addFlash('error', sprintf('The category “%s” already exists.', $existing->getName()));
        } else {
            $category->setName($name);
            $em->flush();
            $this->addFlash('success', sprintf('Category renamed to “%s”.', $name));
        }

        return $this->redirectToRoute('library_index', ['category' => $category->getId()]);
    }

    #[Route('/chat/library/categories/{id}/delete', name: 'library_category_delete', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function delete(Category $category, Request $request, EntityManagerInterface $em): Response
    {
        $this->denyUnlessOwned($category);
        if (!$this->isCsrfTokenValid('category-delete-'.$category->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $name = $category->getName();
        // The join rows cascade in the database; the books themselves are untouched.
        $em->remove($category);
        $em->flush();
        $this->addFlash('success', sprintf('Category “%s” deleted. Its books are still in your library.', $name));

        return $this->redirectToRoute('library_index');
    }

    private function denyUnlessOwned(Category $category): void
    {
        /** @var User $user */
        $user = $this->getUser();
        if ($category->getOwner()->getId() !== $user->getId()) {
            throw $this->createNotFoundException();
        }
    }
}
