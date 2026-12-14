<?php

declare(strict_types=1);

namespace Plugin\Imperium\Hello\Controller;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Plugin\Imperium\Hello\Dto\GreetingInput;
use Plugin\Imperium\Hello\Entity\Greeting;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Routes montées par le cœur sous /api/ext/imperium.hello (authentification complète exigée).
 * Droits déclarés dans plugin.json, importés à l'installation : imperium.hello.greetings.*.
 */
#[Route('/greetings')]
final class GreetingController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    #[IsGranted('imperium.hello.greetings.view')]
    public function list(): JsonResponse
    {
        $greetings = $this->em->getRepository(Greeting::class)->findBy([], ['createdAt' => 'DESC'], 50);

        return $this->json(array_map(self::output(...), $greetings));
    }

    #[Route('', name: 'create', methods: ['POST'])]
    #[IsGranted('imperium.hello.greetings.create')]
    public function create(#[CurrentUser] User $user, #[MapRequestPayload] GreetingInput $input): JsonResponse
    {
        $greeting = new Greeting($user, $input->message);
        $this->em->persist($greeting);
        $this->em->flush();

        return $this->json(self::output($greeting), Response::HTTP_CREATED);
    }

    /** @return array{id: string, message: string, author: string, createdAt: string} */
    private static function output(Greeting $greeting): array
    {
        return [
            'id' => (string) $greeting->getId(),
            'message' => $greeting->getMessage(),
            'author' => $greeting->getAuthor()->getDisplayName(),
            'createdAt' => $greeting->getCreatedAt()->format(\DATE_ATOM),
        ];
    }
}
