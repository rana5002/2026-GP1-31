<img width="126" height="173" alt="logo" src="https://github.com/user-attachments/assets/2780d448-88a9-4b93-a9b6-3b3c95f2b595" />

Ufuq 
-----------------------

Introduction
-----------------------

A centralized web platform for training programs and professional courses in Saudi Arabia. Graduation project, IT496, Information Technology Department, King Saud University.

Training programs and courses in Saudi Arabia are scattered across many places. Ufuq brings them together: users discover, filter and review opportunities, companies publish them, and an administrator verifies companies.

Features: registration with email verification, login, password reset, profile management, search and filters, opportunity details, favorites, reviews, personalized recommendations, company and admin opportunity management.


Technologies Used
-----------------------
| Part | Technology |
|---|---|
| Back end | PHP, PHPMailer, Composer |
| Front end | HTML, CSS, JavaScript |
| Database | MySQL (Clever Cloud) |
| Recommender | Python, FastAPI, Uvicorn, scikit-learn, pandas, NumPy |
| Email | Gmail SMTP |
| Local server | MAMP (Apache) |
| Tools | Git, GitHub, Jira, VS Code |


Launch Instructions
-----------------------
**Requirements:** MAMP, Composer

| Step | Action |
|---|---|
| 1 | Download the project from GitHub (**Code** → **Download ZIP**) and unzip it |
| 2 | In the `Ufuq-Final` folder, run `composer install` |
| 3 | Copy `.env.example` to `.env` and fill in the values (database and email details come from the team) |
| 4 | In MAMP: **Preferences** → **Server** → set **Document Root** to `Ufuq-Final`, then click **Start** |
| 5 | Open `http://localhost:8888/` |

### Recommendations 

Start **Uvicorn** to see recommendations. In the `recommender` folder, run:

```bash
uvicorn reco.service:app --port 8000
```

First time only: install Python 3.10+ and run `pip install -r requirements.txt`.



