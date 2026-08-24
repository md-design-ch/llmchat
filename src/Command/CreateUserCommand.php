<?php
namespace App\Command;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

#[AsCommand(name: 'app:create-user', description: 'Create a username/password login')]
class CreateUserCommand extends Command
{
    public function __construct(private EntityManagerInterface $em, private UserPasswordHasherInterface $hasher) { parent::__construct(); }
    protected function configure(): void { $this->addArgument('username', InputArgument::REQUIRED)->addArgument('password', InputArgument::OPTIONAL, 'Omit to enter it securely'); }
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $username = trim((string) $input->getArgument('username'));
        if ($username === '' || mb_strlen($username) > 80) { $output->writeln('<error>Username must contain 1–80 characters.</error>'); return Command::INVALID; }
        if ($this->em->getRepository(User::class)->findOneBy(['username' => $username])) { $output->writeln('<error>Username already exists.</error>'); return Command::FAILURE; }
        $password = $input->getArgument('password');
        if ($password === null) { $q = new Question('Password: '); $q->setHidden(true)->setHiddenFallback(false); $password = $this->getHelper('question')->ask($input, $output, $q); }
        if (!is_string($password) || strlen($password) < 10) { $output->writeln('<error>Password must be at least 10 characters.</error>'); return Command::INVALID; }
        $user = new User($username); $user->setPassword($this->hasher->hashPassword($user, $password));
        $this->em->persist($user); $this->em->flush();
        $output->writeln(sprintf('<info>User "%s" created.</info>', $username)); return Command::SUCCESS;
    }
}
