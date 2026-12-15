# AI usage
 
I used AI tools on this challenge, mostly Claude in a chat window and copilot in the vscode. The brief says I'm accountable for every line, so here is honestly what it did, what I did, and how I checked it.
 
## Where it helped
 
- **Planning.** I'd never built this kind of importer, so I asked for a step-by-step breakdown of the features and a sensible order to build them in. That became the structure of `src/Import/`.
- **Windows and Docker setup.** I hit several problems on Windows (Docker engine not running, an `input/output error` from corrupted Docker storage, a missing PostgreSQL driver in the PHP image). I pasted the error messages and followed the suggested fixes.
- **First draft of the import core.** The streaming CSV reader, row parser, the two-pass classifier, and the batched upsert started as an AI draft. I then read it through, ran it against the sample file, and adjusted it mostly for the logic that was intended by the breif.
- **Tests and documentation.** The PHPUnit tests, README, DECISIONS.md and this file were drafted with AI help and then edited by me.
 
## Where I did the work myself
 
- The React UI and the HTTP API here I used Copilot in vscode for most of boilerplate and first skelaton of the UI then adjusted it as I wanted.
- Choosing what to do about the open questions in DECISIONS.md (the AI proposed options; I made the call where I could explain it).
- Running everything: the CLI against the sample file, the Docker setup, and the tests.
 
## One place the AI was wrong
 
1. Docker Memory Limit
Initially, I assumed that setting memory_limit=128M in the Docker Compose command would apply to every PHP execution inside the container. However, I later discovered that docker compose run replaces the service's original command, meaning the memory limit wasn't always applied. I corrected this by explicitly passing the memory limit when executing CLI commands and running large-file tests.
2. CSV Memory Optimisation
Initially, AI suggested reading the entire CSV file into an array before processing it. This worked for smaller files, but I realised it could consume excessive memory when handling 200,000 records. I changed the implementation to use PHP's fgetcsv() to process records one at a time and used hashed keys to keep memory consumption manageable.
4. Dry-Run Database Safety
Initially, the AI-generated implementation didn't clearly separate previewing records from writing them to the database. I realised that previewing an import should never modify existing records. I separated the classification and database-writing stages so that changes are only applied after the user explicitly confirms the import.
6. Docker Networking Issue
Initially, the React application used localhost:8080 to communicate with the PHP API. However, this caused connectivity issues when running through Docker because localhost inside a container refers to that container itself. I fixed this by configuring the Vite proxy to use the Docker Compose service name api instead. 
## How I checked AI output
 
- I read every file before keeping it and made sure I could explain it.
- I wrote tests for the behaviour I care most about (reason codes, precedence rules, "invalid rows take no part", idempotency, stale data, concurrency, 200,000 rows) rather than trusting that the code was right.
- I ran the importer twice on the same file and checked the second run changed nothing.
- In my experience AI is good at boilerplate and weak at the fiddly business rules, so those are the parts I tested hardest.
 